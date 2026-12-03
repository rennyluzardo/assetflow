<?php

namespace App\Services\Dashboard;

use App\Enums\ClasificacionPortatilEnum;
use App\Enums\EstadoEquipoEnum;
use App\Enums\ModuloIntervencionEnum;
use App\Enums\TipoGestionEnum;
use App\Http\Requests\Dashboard\DashboardRequest;
use App\Models\Equipo;
use App\Models\GarantiaPortatil;
use App\Models\InventarioGeneral;
use App\Models\TrasladoEquipo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Control operativo del taller: KPIs, distribución por estado y productividad
 * por analista/estación, más la exportación en streaming de la bitácora.
 *
 * Regla RBAC crítica: si el usuario no es `admin`, todas las métricas se
 * filtran estrictamente por `analista_intervencion = $user->id`.
 */
final class DashboardService
{
    /** Meta diaria base: 10 intervenciones por técnico. */
    private const META_DIARIA = 10;

    /** SLA operativo: máx. 4 días entre `fecha_cargue` y `fecha_intervencion`. */
    private const SLA_DIAS = 4;

    /**
     * Escalera de bonos por cumplimiento mensual de la meta de productividad.
     *
     * @var array<int, int> Umbral mínimo de % -> % de bono.
     */
    private const BONOS = [
        87 => 15,
        85 => 10,
        83 => 5,
    ];

    /** Estados intermedios que mantienen el flujo abierto (cuellos de botella). */
    private const ESTADOS_EN_TRANSITO = [
        EstadoEquipoEnum::POR_SOPLAR,
        EstadoEquipoEnum::PENDIENTE_GARANTIA,
        EstadoEquipoEnum::POR_REACONDICIONAR,
    ];

    /** Etiquetas cortas de los 12 meses para la serie `ingresos_por_mes`. */
    private const MESES = [
        1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr', 5 => 'May', 6 => 'Jun',
        7 => 'Jul', 8 => 'Ago', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic',
    ];

    /**
     * @return array<string, mixed>
     */
    public function metricas(User $user, DashboardRequest $request): array
    {
        $periodo = $request->periodo();
        [$inicio, $fin, $dias] = $this->rango($periodo, $request->fechaInicio(), $request->fechaFin());

        $base = $this->baseQuery($user, $request);
        $intervenciones = $this->intervencionesQuery($user, $request, $inicio, $fin);

        return [
            'periodo' => $periodo,
            'desde' => $inicio->toIso8601String(),
            'hasta' => $fin->toIso8601String(),
            'dias' => $dias,
            'meta_diaria' => self::META_DIARIA,
            'sla_dias' => self::SLA_DIAS,
            'solo_propio' => $this->esSoloPropio($user),
            'catalogos' => $this->catalogos(),
            'kpis' => [
                'total_inventario' => (clone $base)->count(),
                'cerrados' => (clone $base)->where('intervenido', true)->count(),
                'en_transito' => (clone $base)->whereIn('estado_actual', $this->estadosEnTransito())->count(),
                'intervenciones_periodo' => (clone $intervenciones)->count(),
            ],
            'ingresos_por_mes' => $this->ingresosPorMes($base, $this->anioKpi($request)),
            'conteo_por_estado' => $this->conteoPorEstado($base),
            'desglose_por_gestion' => $this->desglosePorGestion($base),
            'productividad' => [
                'global' => $this->productividadGlobal($intervenciones, $dias),
                'por_analista' => $this->productividadPorAnalista($intervenciones, $dias),
                'por_estacion' => $this->productividadPorEstacion($intervenciones),
            ],
        ];
    }

    /**
     * Resuelve la bitácora completa (cabeceras + filas) respetando el RBAC de
     * "solo propio". La columna "Observaciones" se asocia al activo según la
     * estación que lo intervino.
     *
     * @return array{cabeceras: list<string>, filas: list<list<string>>}
     */
    public function bitacora(User $user, DashboardRequest $request): array
    {
        $periodo = $request->periodo();
        [$inicio, $fin] = $this->rango($periodo, $request->fechaInicio(), $request->fechaFin());

        $query = $this->intervencionesQuery($user, $request, $inicio, $fin)->orderBy('id');

        $placas = (clone $query)->pluck('placa_id')->unique();

        $equiposPorPlaca = Equipo::whereIn('placa_id', $placas)
            ->orderBy('id')
            ->get()
            ->keyBy('placa_id');

        $portatilesPorPlaca = GarantiaPortatil::whereIn('placa_id', $placas)
            ->orderBy('id')
            ->get()
            ->keyBy('placa_id');

        $nombres = User::whereIn('id', (clone $query)->pluck('analista_intervencion')->filter())
            ->pluck('name', 'id');

        $filas = [];

        foreach ($query->cursor() as $fila) {
            $filas[] = $this->columnas($fila, $equiposPorPlaca, $portatilesPorPlaca, $nombres);
        }

        return [
            'cabeceras' => $this->cabeceras(),
            'filas' => $filas,
        ];
    }

    private function baseQuery(User $user, DashboardRequest $request): Builder
    {
        $query = InventarioGeneral::query();

        if ($this->esSoloPropio($user)) {
            $query->where('analista_intervencion', $user->id);
        }

        if ($modulo = $request->validated('modulo')) {
            $query->where('modulo_intervencion', strtolower($modulo));
        }

        if ($estado = $request->validated('estado')) {
            $query->where('estado_actual', $estado);
        }

        if ($tipo = $request->validated('tipo_equipo')) {
            $query->whereRaw('LOWER(descripcion) = ?', [strtolower($tipo)]);
        }

        $this->aplicarFiltroTipoGestion($query, $request);

        return $query;
    }

    /**
     * Filtra por tipo de gestión / clasificación sobre la tabla de detalle que
     * corresponda al módulo activo: `garantia_portatil.clasificacion` para
     * portátiles y `equipos.tipo_gestion` para CPUs (incluido el soplado, que
     * deriva de un CPU). Sin módulo seleccionado combina ambas tablas con OR.
     */
    private function aplicarFiltroTipoGestion(Builder $query, DashboardRequest $request): void
    {
        $tipo = $request->validated('tipo_gestion');
        if (! $tipo) {
            return;
        }

        $modulo = $request->validated('modulo');
        $filtraPortatiles = $modulo === null || $modulo === ModuloIntervencionEnum::PORTATILES->value;
        $filtraCpus = $modulo === null || in_array(
            $modulo,
            [ModuloIntervencionEnum::EQUIPOS->value, ModuloIntervencionEnum::SOPLADO->value],
            true,
        );

        $query->where(function (Builder $sub) use ($tipo, $filtraPortatiles, $filtraCpus): void {
            if ($filtraPortatiles) {
                $sub->whereHas(
                    'garantiasPortatil',
                    fn (Builder $q) => $q->whereRaw('UPPER(clasificacion) = ?', [$tipo]),
                );
            }

            if ($filtraCpus) {
                if ($filtraPortatiles) {
                    $sub->orWhereHas(
                        'equipos',
                        fn (Builder $q) => $q->whereRaw('UPPER(tipo_gestion) = ?', [$tipo]),
                    );
                } else {
                    $sub->whereHas(
                        'equipos',
                        fn (Builder $q) => $q->whereRaw('UPPER(tipo_gestion) = ?', [$tipo]),
                    );
                }
            }
        });
    }

    private function intervencionesQuery(
        User $user,
        DashboardRequest $request,
        Carbon $inicio,
        Carbon $fin,
    ): Builder {
        return $this->baseQuery($user, $request)
            ->whereNotNull('fecha_intervencion')
            ->whereBetween('fecha_intervencion', [$inicio, $fin]);
    }

    /**
     * Año de la serie `ingresos_por_mes`: el año en curso salvo que el usuario
     * acote un rango explícito de fechas, en cuyo caso se toma el año de inicio
     * de dicho rango. El selector rápido `periodo` no altera la serie: el KPI
     * representa el acumulado de los 12 meses del año, de modo que al estar en
     * `Hoy` sigue mostrando el acumulado real del año completo.
     */
    private function anioKpi(DashboardRequest $request): int
    {
        $inicio = $request->fechaInicio();
        $fin = $request->fechaFin();

        if ($inicio !== null && $fin !== null) {
            return $inicio->year;
        }

        return now()->year;
    }

    /**
     * Serie completa de 12 meses (Ene→Dic) con el total de activos formalmente
     * recibidos en el taller durante el año indicado. Aplica la misma regla de
     * recepción que `InventarioGeneral::scopeRecibidos()` (`num_traslado` sellado
     * y sin traslados ABIERTO/EN_TRANSITO), por lo que los equipos que solo
     * figuran en un traslado abierto o en tránsito no se contabilizan.
     *
     * La fecha de ingreso se toma de la recepción más temprana registrada en
     * `traslado_equipos.recibido_at` (evitando duplicar un activo con múltiples
     * traslados internos) y cae a `inventario_general.created_at` para los
     * registros creados sin historial en `traslado_equipos`. La agrupación por
     * mes se resuelve en PHP a partir de los timestamps ya filtrados por año, por
     * lo que es compatible con PostgreSQL y SQLite sin funciones SQL de un solo
     * motor.
     *
     * @return list<array{mes: int, label: string, total: int}>
     */
    private function ingresosPorMes(Builder $base, int $anio): array
    {
        $recibidos = (clone $base)->recibidos()->get(['id', 'created_at']);

        $minRecibido = $this->fechasIngreso($recibidos->pluck('id')->all());

        $totales = array_fill(1, 12, 0);

        foreach ($recibidos as $fila) {
            $fecha = $minRecibido[$fila->id] ?? $fila->created_at;

            if ($fecha === null || $fecha->year !== $anio) {
                continue;
            }

            $totales[$fecha->month]++;
        }

        $serie = [];

        foreach (self::MESES as $mes => $label) {
            $serie[] = ['mes' => $mes, 'label' => $label, 'total' => $totales[$mes]];
        }

        return $serie;
    }

    /**
     * Recepción más temprana por activo según el historial de `traslado_equipos`
     * (solo pivotes ya verificados). Se resuelve en PHP (no con MIN() SQL) para
     * mantener el mismo comportamiento en SQLite y PostgreSQL y aprovechar el
     * cast `datetime` del modelo.
     *
     * @param  list<int>  $ids
     * @return array<int, Carbon>
     */
    private function fechasIngreso(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $min = [];

        foreach (TrasladoEquipo::whereIn('inventario_id', $ids)
            ->whereNotNull('recibido_at')
            ->get(['inventario_id', 'recibido_at']) as $pivote) {
            $fecha = $pivote->recibido_at;

            if ($fecha === null) {
                continue;
            }

            $clave = (int) $pivote->inventario_id;

            if (! isset($min[$clave]) || $fecha->lt($min[$clave])) {
                $min[$clave] = $fecha;
            }
        }

        return $min;
    }

    private function esSoloPropio(User $user): bool
    {
        return ! $user->hasRole('admin');
    }

    /**
     * Rango temporal de las intervenciones. Cuando llegan `fecha_inicio` y
     * `fecha_fin`, tienen prioridad sobre el selector rápido de `periodo` y
     * acotan el filtro entre `inicio 00:00:00` y `fin 23:59:59`.
     *
     * @return array{0: Carbon, 1: Carbon, 2: int}
     */
    private function rango(string $periodo, ?Carbon $inicioExplicito, ?Carbon $finExplicito): array
    {
        if ($inicioExplicito && $finExplicito) {
            $inicio = $inicioExplicito->copy()->startOfDay();
            $fin = $finExplicito->copy()->endOfDay();
            $dias = max(1, (int) $inicio->diffInDays($fin->copy()->startOfDay()) + 1);

            return [$inicio, $fin, $dias];
        }

        $fin = now();

        $inicio = match ($periodo) {
            'semana' => now()->startOfWeek(),
            'mes' => now()->startOfMonth(),
            'anio' => now()->startOfYear(),
            default => now()->startOfDay(),
        };

        $dias = match ($periodo) {
            'semana' => 7,
            'mes' => now()->daysInMonth,
            'anio' => now()->isLeapYear() ? 366 : 365,
            default => 1,
        };

        return [$inicio, $fin, $dias];
    }

    /**
     * @return list<array{estado: string, total: int}>
     */
    private function conteoPorEstado(Builder $base): array
    {
        return (clone $base)
            ->whereNotNull('estado_actual')
            ->selectRaw('estado_actual, COUNT(*) AS total')
            ->groupBy('estado_actual')
            ->get()
            ->map(fn (InventarioGeneral $fila) => [
                'estado' => $this->valorEstado($fila->estado_actual),
                'total' => (int) $fila->total,
            ])
            ->values()
            ->all();
    }

    /**
     * Desglose del inventario filtrado por tipo de gestión (CPUs/soplado) y por
     * clasificación (portátiles), unificando ambas dimensiones en una sola lista
     * ordenada por cantidad descendente.
     *
     * @return list<array{tipo: string, label: string, total: int}>
     */
    private function desglosePorGestion(Builder $base): array
    {
        $ids = (clone $base)->pluck('id')->all();

        $agregado = [];

        foreach (Equipo::whereIn('inventario_general_id', $ids)->pluck('tipo_gestion') as $tipo) {
            $clave = $this->valorGestion($tipo);
            if ($clave === '') {
                continue;
            }

            $agregado[$clave] = ($agregado[$clave] ?? 0) + 1;
        }

        foreach (GarantiaPortatil::whereIn('inventario_general_id', $ids)->pluck('clasificacion') as $tipo) {
            $clave = $this->valorGestion($tipo);
            if ($clave === '') {
                continue;
            }

            $agregado[$clave] = ($agregado[$clave] ?? 0) + 1;
        }

        $resultado = [];

        foreach ($agregado as $tipo => $total) {
            $resultado[] = [
                'tipo' => $tipo,
                'label' => $this->labelGestion($tipo),
                'total' => $total,
            ];
        }

        usort(
            $resultado,
            fn (array $a, array $b) => $b['total'] <=> $a['total'] ?: strcmp($a['tipo'], $b['tipo']),
        );

        return $resultado;
    }

    /**
     * Normaliza el valor de una columna de gestión/clasificación, que puede
     * llegar como enum (si `pluck` aplicó el cast) o como string crudo.
     */
    private function valorGestion(mixed $valor): string
    {
        if ($valor instanceof \BackedEnum) {
            return $valor->value;
        }

        return $valor === null ? '' : (string) $valor;
    }

    /**
     * Catálogos de filtros (independientes del corte activo) para que el
     * frontend derive las opciones del esquema real sin strings desincronizados.
     *
     * @return array<string, mixed>
     */
    private function catalogos(): array
    {
        $estadosCpu = [
            EstadoEquipoEnum::POR_SOPLAR,
            EstadoEquipoEnum::PENDIENTE_GARANTIA,
            EstadoEquipoEnum::POR_REACONDICIONAR,
            EstadoEquipoEnum::COMPLETADO,
            EstadoEquipoEnum::INTERVENIDO,
            EstadoEquipoEnum::BAJA_NO_SIRVE,
        ];

        $estadosPortatil = [
            EstadoEquipoEnum::PENDIENTE_GARANTIA,
            EstadoEquipoEnum::POR_REACONDICIONAR,
            EstadoEquipoEnum::COMPLETADO,
            EstadoEquipoEnum::INTERVENIDO,
            EstadoEquipoEnum::REPOTENCIADO,
            EstadoEquipoEnum::BAJA_NO_SIRVE,
        ];

        $valores = fn (array $casos) => array_map(fn ($caso) => $caso->value, $casos);

        return [
            'modulos' => $valores(ModuloIntervencionEnum::cases()),
            'estados' => $valores(EstadoEquipoEnum::cases()),
            'estados_por_modulo' => [
                ModuloIntervencionEnum::EQUIPOS->value => $valores($estadosCpu),
                ModuloIntervencionEnum::SOPLADO->value => $valores($estadosCpu),
                ModuloIntervencionEnum::PORTATILES->value => $valores($estadosPortatil),
            ],
            'tipos_gestion_por_modulo' => [
                ModuloIntervencionEnum::EQUIPOS->value => $valores(TipoGestionEnum::cases()),
                ModuloIntervencionEnum::SOPLADO->value => $valores(TipoGestionEnum::cases()),
                ModuloIntervencionEnum::PORTATILES->value => $valores(ClasificacionPortatilEnum::cases()),
            ],
        ];
    }

    private function labelGestion(string $tipo): string
    {
        return TipoGestionEnum::tryFrom($tipo)?->label()
            ?? ClasificacionPortatilEnum::tryFrom($tipo)?->label()
            ?? $tipo;
    }

    /**
     * Productividad agregada de todo el periodo (todos los analistas juntos).
     *
     * @return array{total: int, meta: int, porcentaje: float, bono: int, sla: array{dentro: int, total: int, porcentaje: float}}
     */
    private function productividadGlobal(Builder $intervenciones, int $dias): array
    {
        $total = (clone $intervenciones)->count();
        $meta = self::META_DIARIA * $dias;
        $porcentaje = $meta > 0 ? round($total / $meta * 100, 2) : 0.0;

        return [
            'total' => $total,
            'meta' => $meta,
            'porcentaje' => $porcentaje,
            'bono' => $this->bonoPorcentaje($porcentaje),
            'sla' => $this->cumplimientoSla($intervenciones),
        ];
    }

    /**
     * @return list<array{analista_id: int, nombre: string, total: int, meta: int, porcentaje: float, bono: int, sla: array{dentro: int, total: int, porcentaje: float}}>
     */
    private function productividadPorAnalista(Builder $intervenciones, int $dias): array
    {
        $meta = self::META_DIARIA * $dias;
        $slaPorAnalista = $this->slaPorAnalista($intervenciones);

        return (clone $intervenciones)
            ->whereNotNull('analista_intervencion')
            ->join('users', 'users.id', '=', 'inventario_general.analista_intervencion')
            ->selectRaw('inventario_general.analista_intervencion AS analista_id, users.name AS nombre, COUNT(*) AS total')
            ->groupBy('inventario_general.analista_intervencion', 'users.name')
            ->orderByDesc('total')
            ->get()
            ->map(function (InventarioGeneral $fila) use ($meta, $slaPorAnalista): array {
                $analistaId = (int) $fila->analista_id;
                $total = (int) $fila->total;
                $porcentaje = $meta > 0 ? round($total / $meta * 100, 2) : 0.0;
                $sla = $slaPorAnalista[$analistaId] ?? ['dentro' => 0, 'total' => 0];

                return [
                    'analista_id' => $analistaId,
                    'nombre' => $fila->nombre,
                    'total' => $total,
                    'meta' => $meta,
                    'porcentaje' => $porcentaje,
                    'bono' => $this->bonoPorcentaje($porcentaje),
                    'sla' => [
                        'dentro' => $sla['dentro'],
                        'total' => $sla['total'],
                        'porcentaje' => $sla['total'] > 0
                            ? round($sla['dentro'] / $sla['total'] * 100, 2)
                            : 100.0,
                    ],
                ];
            })
            ->all();
    }

    /**
     * % de bono según la escalera de bonos para un % de cumplimiento dado.
     */
    private function bonoPorcentaje(float $porcentaje): int
    {
        foreach (self::BONOS as $umbral => $bono) {
            if ($porcentaje >= $umbral) {
                return $bono;
            }
        }

        return 0;
    }

    /**
     * Cumplimiento del SLA (fecha_cargue -> fecha_intervencion <= 4 días) sobre
     * el conjunto completo de intervenciones del periodo.
     *
     * @return array{dentro: int, total: int, porcentaje: float}
     */
    private function cumplimientoSla(Builder $intervenciones): array
    {
        $filas = (clone $intervenciones)->whereNotNull('fecha_cargue')
            ->get(['fecha_cargue', 'fecha_intervencion']);

        $dentro = 0;
        $total = $filas->count();

        foreach ($filas as $fila) {
            if ($this->cumpleSla($fila)) {
                $dentro++;
            }
        }

        return [
            'dentro' => $dentro,
            'total' => $total,
            'porcentaje' => $total > 0 ? round($dentro / $total * 100, 2) : 100.0,
        ];
    }

    /**
     * @return array<int, array{dentro: int, total: int}>
     */
    private function slaPorAnalista(Builder $intervenciones): array
    {
        $filas = (clone $intervenciones)
            ->whereNotNull('analista_intervencion')
            ->whereNotNull('fecha_cargue')
            ->get(['analista_intervencion', 'fecha_cargue', 'fecha_intervencion']);

        $resumen = [];

        foreach ($filas as $fila) {
            $id = (int) $fila->analista_intervencion;
            $resumen[$id] ??= ['dentro' => 0, 'total' => 0];
            $resumen[$id]['total']++;

            if ($this->cumpleSla($fila)) {
                $resumen[$id]['dentro']++;
            }
        }

        return $resumen;
    }

    private function cumpleSla(InventarioGeneral $fila): bool
    {
        $cargue = $fila->fecha_cargue;
        $intervencion = $fila->fecha_intervencion;

        if ($cargue === null || $intervencion === null || $intervencion->lt($cargue)) {
            return false;
        }

        return $cargue->diffInDays($intervencion) <= self::SLA_DIAS;
    }

    /**
     * @return list<array{estacion: string, label: string, total: int}>
     */
    private function productividadPorEstacion(Builder $intervenciones): array
    {
        return (clone $intervenciones)
            ->whereNotNull('modulo_intervencion')
            ->selectRaw('modulo_intervencion, COUNT(*) AS total')
            ->groupBy('modulo_intervencion')
            ->orderByDesc('total')
            ->get()
            ->map(fn (InventarioGeneral $fila) => [
                'estacion' => $fila->modulo_intervencion,
                'label' => $this->labelModulo($fila->modulo_intervencion),
                'total' => (int) $fila->total,
            ])
            ->all();
    }

    /**
     * @return list<string>
     */
    private function cabeceras(): array
    {
        return [
            'ID/Radicado',
            'Num Traslado',
            'Placa',
            'Serial',
            'Modulo Atendido',
            'Referencia',
            'Tipo Gestion / Clasificacion',
            'Ubicacion Destino',
            'Estado Actual',
            'Analista',
            'Fecha Intervencion',
            'Observaciones',
        ];
    }

    /**
     * @param  Collection<int, Equipo>  $equiposPorPlaca
     * @param  Collection<int, GarantiaPortatil>  $portatilesPorPlaca
     * @param  Collection<int, string>  $nombres
     * @return list<string>
     */
    private function columnas(
        InventarioGeneral $fila,
        Collection $equiposPorPlaca,
        Collection $portatilesPorPlaca,
        Collection $nombres,
    ): array {
        $modulo = $fila->modulo_intervencion;
        $placa = $fila->placa_id;

        $equipo = $equiposPorPlaca->get($placa);
        $portatil = $portatilesPorPlaca->get($placa);

        $tipoGestion = match (true) {
            $modulo === ModuloIntervencionEnum::PORTATILES->value => $portatil?->clasificacion?->label() ?? '',
            $modulo === ModuloIntervencionEnum::EQUIPOS->value,
            $modulo === ModuloIntervencionEnum::SOPLADO->value => $equipo?->tipo_gestion?->label() ?? '',
            default => '',
        };

        // El texto libre registrado en la estación que intervino el activo:
        // los portátiles viven en `garantia_portatil` y los CPUs (y el soplado
        // derivado de un CPU) en `equipos`.
        $observaciones = match (true) {
            $modulo === ModuloIntervencionEnum::PORTATILES->value => $portatil?->observaciones ?? '',
            default => $equipo?->observaciones ?? '',
        };

        return [
            (string) $fila->id,
            $fila->num_traslado,
            $fila->placa_id,
            $fila->serial,
            $this->labelModulo($modulo),
            $fila->referencia ?? '',
            $tipoGestion,
            $fila->ubicacion_actual ?? '',
            $fila->estado_actual?->label() ?? '',
            $nombres->get($fila->analista_intervencion) ?? '',
            $fila->fecha_intervencion?->toDateTimeString() ?? '',
            $observaciones,
        ];
    }

    /**
     * @return list<string>
     */
    private function estadosEnTransito(): array
    {
        return array_map(fn (EstadoEquipoEnum $estado) => $estado->value, self::ESTADOS_EN_TRANSITO);
    }

    private function valorEstado(mixed $estado): string
    {
        return $estado instanceof EstadoEquipoEnum ? $estado->value : (string) $estado;
    }

    private function labelModulo(?string $modulo): string
    {
        if ($modulo === null) {
            return '';
        }

        return ModuloIntervencionEnum::tryFrom($modulo)?->label() ?? $modulo;
    }
}
