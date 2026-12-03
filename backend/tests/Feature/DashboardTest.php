<?php

use App\Enums\TrasladoEstadoEnum;
use App\Models\Equipo;
use App\Models\GarantiaPortatil;
use App\Models\InventarioGeneral;
use App\Models\Traslado;
use App\Models\TrasladoEquipo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    Permission::findOrCreate('dashboard.ver_solo_propio');
    Role::firstOrCreate(['name' => 'admin']);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/** Crea un CPU intervenido en `equipos` con su detalle en la tabla `equipos`. */
function crearDashboardCpu(User $analista, string $estado, string $tipoGestion, array $overrides = []): InventarioGeneral
{
    $inv = InventarioGeneral::factory()->create(array_merge([
        'descripcion' => 'CPU',
        'analista_intervencion' => $analista->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => $estado,
        'intervenido' => in_array($estado, ['COMPLETADO', 'INTERVENIDO', 'REPOTENCIADO', 'BAJA_NO_SIRVE'], true),
        'fecha_intervencion' => now(),
    ], $overrides));

    Equipo::create([
        'inventario_general_id' => $inv->id,
        'placa_id' => $inv->placa_id,
        'serial' => $inv->serial,
        'descripcion' => 'CPU',
        'num_traslado' => $inv->num_traslado,
        'tipo_gestion' => $tipoGestion,
        'ubicacion_destino' => 'ALMACEN',
        'estado' => $estado,
        'analista_id' => $analista->id,
    ]);

    return $inv;
}

/** Crea un portátil intervenido en `garantia_portatil` con su detalle. */
function crearDashboardPortatil(User $analista, string $estado, string $clasificacion, array $overrides = []): InventarioGeneral
{
    $inv = InventarioGeneral::factory()->create(array_merge([
        'descripcion' => 'PORTATIL',
        'analista_intervencion' => $analista->id,
        'modulo_intervencion' => 'portatiles',
        'estado_actual' => $estado,
        'intervenido' => in_array($estado, ['COMPLETADO', 'INTERVENIDO', 'REPOTENCIADO', 'BAJA_NO_SIRVE'], true),
        'fecha_intervencion' => now(),
    ], $overrides));

    GarantiaPortatil::create([
        'inventario_general_id' => $inv->id,
        'placa_id' => $inv->placa_id,
        'serial' => $inv->serial,
        'marca' => $inv->marca,
        'referencia' => $inv->referencia,
        'num_traslado' => $inv->num_traslado,
        'clasificacion' => $clasificacion,
        'test_lenovo' => true,
        'ubicacion_destino' => 'ALMACEN',
        'estado' => $estado,
        'analista_id' => $analista->id,
    ]);

    return $inv;
}

/**
 * Crea un activo formalmente recibido en el taller: traslado RECIBIDO con su
 * pivote `traslado_equipos` verificado en la fecha indicada, y su fila de
 * inventario con el `num_traslado` sellado.
 */
function crearIngresoRecibido(User $analista, Carbon $recibidoEn): InventarioGeneral
{
    $traslado = Traslado::create([
        'codigo' => 'TR-ING-'.uniqid(),
        'zona_origen' => 'BOGOTA',
        'ubicacion_origen' => 'ALMACEN',
        'zona_destino' => 'BOGOTA',
        'ubicacion_destino' => 'SALA_DE_GARANTIA',
        'estado' => TrasladoEstadoEnum::RECIBIDO,
        'recibido_at' => $recibidoEn,
    ]);

    $inv = InventarioGeneral::factory()->create([
        'num_traslado' => $traslado->codigo,
        'analista_intervencion' => $analista->id,
    ]);

    TrasladoEquipo::create([
        'traslado_id' => $traslado->id,
        'inventario_id' => $inv->id,
        'placa_id' => $inv->placa_id,
        'recibido' => true,
        'recibido_at' => $recibidoEn,
    ]);

    return $inv;
}

/** Crea un activo que aún viaja en un traslado ABIERTO (sin recibir). */
function crearIngresoAbierto(User $analista): InventarioGeneral
{
    $traslado = Traslado::create([
        'codigo' => 'TR-ING-'.uniqid(),
        'zona_destino' => 'BOGOTA',
        'ubicacion_destino' => 'SALA_DE_GARANTIA',
        'estado' => TrasladoEstadoEnum::ABIERTO,
    ]);

    $inv = InventarioGeneral::factory()->create([
        'num_traslado' => $traslado->codigo,
        'analista_intervencion' => $analista->id,
    ]);

    TrasladoEquipo::create([
        'traslado_id' => $traslado->id,
        'inventario_id' => $inv->id,
        'placa_id' => $inv->placa_id,
        'recibido' => false,
        'recibido_at' => null,
    ]);

    return $inv;
}

it('muestra métricas globales del taller para admin', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    $a = User::factory()->create(['name' => 'Analista A']);
    $b = User::factory()->create(['name' => 'Analista B']);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $a->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $b->id,
        'modulo_intervencion' => 'portatiles',
        'estado_actual' => 'INTERVENIDO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $a->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'POR_SOPLAR',
        'intervenido' => false,
        'fecha_intervencion' => now(),
    ]);

    Sanctum::actingAs($admin);

    $respuesta = $this->getJson('/api/dashboard?periodo=anio')->assertOk();

    expect($respuesta->json('data.solo_propio'))->toBeFalse();
    expect($respuesta->json('data.kpis.total_inventario'))->toBe(3);
    expect($respuesta->json('data.kpis.cerrados'))->toBe(2);
    expect($respuesta->json('data.kpis.en_transito'))->toBe(1);
    expect($respuesta->json('data.kpis.intervenciones_periodo'))->toBe(3);
    expect(count($respuesta->json('data.productividad.por_analista')))->toBe(2);
});

it('aísla estrictamente las métricas para un usuario con dashboard.ver_solo_propio', function () {
    $a = User::factory()->create(['name' => 'Analista A']);
    $a->givePermissionTo('dashboard.ver_solo_propio');

    $b = User::factory()->create(['name' => 'Analista B']);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $a->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $a->id,
        'modulo_intervencion' => 'soplado',
        'estado_actual' => 'POR_SOPLAR',
        'intervenido' => false,
        'fecha_intervencion' => now(),
    ]);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $b->id,
        'modulo_intervencion' => 'portatiles',
        'estado_actual' => 'INTERVENIDO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    Sanctum::actingAs($a);

    $respuesta = $this->getJson('/api/dashboard?periodo=anio')->assertOk();

    expect($respuesta->json('data.solo_propio'))->toBeTrue();
    expect($respuesta->json('data.kpis.total_inventario'))->toBe(2);
    expect($respuesta->json('data.kpis.cerrados'))->toBe(1);
    expect($respuesta->json('data.kpis.en_transito'))->toBe(1);

    $analistas = collect($respuesta->json('data.productividad.por_analista'))->pluck('analista_id')->all();
    expect($analistas)->toBe([$a->id]);
});

it('filtra las intervenciones por rango temporal', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $admin->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $admin->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_intervencion' => now()->subDays(10),
    ]);

    Sanctum::actingAs($admin);

    expect($this->getJson('/api/dashboard?periodo=hoy')->json('data.kpis.intervenciones_periodo'))->toBe(1);
    // `periodo=anio` captura ambos registros con independencia del día del mes.
    expect($this->getJson('/api/dashboard?periodo=anio')->json('data.kpis.intervenciones_periodo'))->toBe(2);
});

it('prioriza el rango explícito de fechas sobre el periodo', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $admin->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    InventarioGeneral::factory()->create([
        'analista_intervencion' => $admin->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_intervencion' => now()->subDays(10),
    ]);

    Sanctum::actingAs($admin);

    $hoy = now()->toDateString();
    $hace10 = now()->subDays(10)->toDateString();

    // `periodo=anio` cubriría ambas intervenciones; el rango explícito de hoy lo restringe a 1.
    expect(
        $this->getJson("/api/dashboard?periodo=anio&fecha_inicio={$hoy}&fecha_fin={$hoy}")
            ->assertOk()
            ->json('data.kpis.intervenciones_periodo'),
    )->toBe(1);

    expect(
        $this->getJson("/api/dashboard?periodo=anio&fecha_inicio={$hace10}&fecha_fin={$hoy}")
            ->assertOk()
            ->json('data.kpis.intervenciones_periodo'),
    )->toBe(2);
});

it('exporta una bitácora XLSX con la columna Observaciones', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    $inventario = InventarioGeneral::factory()->create([
        'placa_id' => 'AF-DASH-XLSX',
        'num_traslado' => 'TR-777',
        'referencia' => 'ThinkPad T14',
        'modulo_intervencion' => 'portatiles',
        'estado_actual' => 'INTERVENIDO',
        'ubicacion_actual' => 'ALMACEN',
        'analista_intervencion' => $admin->id,
        'fecha_intervencion' => now(),
        'intervenido' => true,
    ]);

    GarantiaPortatil::create([
        'inventario_general_id' => $inventario->id,
        'placa_id' => 'AF-DASH-XLSX',
        'serial' => $inventario->serial,
        'marca' => $inventario->marca,
        'referencia' => $inventario->referencia,
        'num_traslado' => 'TR-777',
        'clasificacion' => 'GARANTIA',
        'test_lenovo' => true,
        'serial_disco' => 'DISCO-1',
        'ubicacion_destino' => 'ALMACEN',
        'estado' => 'INTERVENIDO',
        'observaciones' => 'Bisagra reemplazada en garantía de fábrica.',
        'analista_id' => $admin->id,
    ]);

    Sanctum::actingAs($admin);

    $respuesta = $this->get('/api/dashboard/exportar?periodo=anio')->assertOk();

    // La descarga es un libro de cálculo .xlsx, no CSV.
    expect($respuesta->headers->get('content-disposition'))->toContain('.xlsx');
    expect($respuesta->headers->get('content-type'))->toContain('spreadsheetml');

    $hoja = IOFactory::load($respuesta->getFile()->getPathname())
        ->getActiveSheet();

    $cabeceras = array_values($hoja->rangeToArray('A1:L1')[0]);
    expect($cabeceras)->toContain('Observaciones');
    expect($cabeceras)->toContain('ID/Radicado');
    expect($cabeceras)->toContain('Num Traslado');

    $valores = array_values($hoja->rangeToArray('A2:L2')[0]);
    expect($valores)->toContain('AF-DASH-XLSX');
    expect($valores)->toContain('TR-777');
    expect($valores)->toContain('Garantía');
    expect($valores)->toContain('Bisagra reemplazada en garantía de fábrica.');
});

it('calcula el SLA de 4 días (fecha_cargue -> fecha_intervencion)', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    $a = User::factory()->create(['name' => 'Analista A']);

    // Dentro del SLA: cargue hoy, intervención hoy (0 días).
    InventarioGeneral::factory()->create([
        'analista_intervencion' => $a->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_cargue' => now(),
        'fecha_intervencion' => now(),
    ]);

    // Fuera del SLA: cargue hace 10 días, intervención hoy (10 días).
    InventarioGeneral::factory()->create([
        'analista_intervencion' => $a->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_cargue' => now()->subDays(10),
        'fecha_intervencion' => now(),
    ]);

    Sanctum::actingAs($admin);

    $respuesta = $this->getJson('/api/dashboard?periodo=hoy')->assertOk();

    expect($respuesta->json('data.sla_dias'))->toBe(4);
    expect($respuesta->json('data.productividad.global.sla.total'))->toBe(2);
    expect($respuesta->json('data.productividad.global.sla.dentro'))->toBe(1);
    expect($respuesta->json('data.productividad.global.sla.porcentaje'))->toEqual(50.0);

    $analista = collect($respuesta->json('data.productividad.por_analista'))
        ->firstWhere('analista_id', $a->id);

    expect($analista['sla'])->toMatchArray(['dentro' => 1, 'total' => 2]);
});

it('otorga el bono máximo (15%) cuando la productividad supera el 87%', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    $a = User::factory()->create(['name' => 'Analista A']);

    // 9 intervenciones en el día: 9/10 = 90% -> bono 15%.
    for ($i = 0; $i < 9; $i++) {
        InventarioGeneral::factory()->create([
            'analista_intervencion' => $a->id,
            'modulo_intervencion' => 'equipos',
            'estado_actual' => 'COMPLETADO',
            'intervenido' => true,
            'fecha_cargue' => now(),
            'fecha_intervencion' => now(),
        ]);
    }

    Sanctum::actingAs($admin);

    $respuesta = $this->getJson('/api/dashboard?periodo=hoy')->assertOk();

    expect($respuesta->json('data.productividad.global.porcentaje'))->toEqual(90.0);
    expect($respuesta->json('data.productividad.global.bono'))->toBe(15);

    $analista = collect($respuesta->json('data.productividad.por_analista'))
        ->firstWhere('analista_id', $a->id);

    expect($analista['porcentaje'])->toEqual(90.0);
    expect($analista['bono'])->toBe(15);
});

it('filtra las métricas por tipo de equipo (CPU / PORTATIL)', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    InventarioGeneral::factory()->create([
        'descripcion' => 'CPU',
        'analista_intervencion' => $admin->id,
        'modulo_intervencion' => 'equipos',
        'estado_actual' => 'COMPLETADO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    InventarioGeneral::factory()->create([
        'descripcion' => 'PORTATIL',
        'analista_intervencion' => $admin->id,
        'modulo_intervencion' => 'portatiles',
        'estado_actual' => 'INTERVENIDO',
        'intervenido' => true,
        'fecha_intervencion' => now(),
    ]);

    Sanctum::actingAs($admin);

    expect($this->getJson('/api/dashboard?periodo=anio&tipo_equipo=CPU')->json('data.kpis.total_inventario'))
        ->toBe(1);
    expect($this->getJson('/api/dashboard?periodo=anio&tipo_equipo=PORTATIL')->json('data.kpis.total_inventario'))
        ->toBe(1);
    expect($this->getJson('/api/dashboard?periodo=anio&tipo_equipo=CPU')->json('data.kpis.intervenciones_periodo'))
        ->toBe(1);
});

it('filtra portátiles por clasificación FUNCIONAL sin mezclar NOVEDAD', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    crearDashboardPortatil($admin, 'COMPLETADO', 'FUNCIONAL');
    crearDashboardPortatil($admin, 'COMPLETADO', 'NOVEDAD');

    Sanctum::actingAs($admin);

    expect($this->getJson('/api/dashboard?periodo=anio&modulo=portatiles')->json('data.kpis.total_inventario'))
        ->toBe(2);

    $respuesta = $this->getJson('/api/dashboard?periodo=anio&modulo=portatiles&tipo_gestion=FUNCIONAL')->assertOk();

    expect($respuesta->json('data.kpis.total_inventario'))->toBe(1);
    expect($respuesta->json('data.kpis.intervenciones_periodo'))->toBe(1);

    $gestiones = collect($respuesta->json('data.desglose_por_gestion'))->pluck('tipo')->all();
    expect($gestiones)->toContain('FUNCIONAL');
    expect($gestiones)->not->toContain('NOVEDAD');
});

it('filtra portátiles por estado Intervenido y Repotenciado', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    crearDashboardPortatil($admin, 'INTERVENIDO', 'INTERVENCION');
    crearDashboardPortatil($admin, 'REPOTENCIADO', 'INTERVENCION');
    crearDashboardPortatil($admin, 'COMPLETADO', 'FUNCIONAL');

    Sanctum::actingAs($admin);

    expect($this->getJson('/api/dashboard?periodo=anio&modulo=portatiles&estado=INTERVENIDO')->json('data.kpis.total_inventario'))
        ->toBe(1);
    expect($this->getJson('/api/dashboard?periodo=anio&modulo=portatiles&estado=REPOTENCIADO')->json('data.kpis.total_inventario'))
        ->toBe(1);
});

it('filtra CPUs por estado Por soplar y tipo de gestión Diagnóstico', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    crearDashboardCpu($admin, 'POR_SOPLAR', 'DIAGNOSTICO');
    crearDashboardCpu($admin, 'POR_SOPLAR', 'NOVEDAD');
    crearDashboardCpu($admin, 'COMPLETADO', 'DIAGNOSTICO');

    Sanctum::actingAs($admin);

    expect($this->getJson('/api/dashboard?periodo=anio&modulo=equipos&estado=POR_SOPLAR')->json('data.kpis.total_inventario'))
        ->toBe(2);
    expect($this->getJson('/api/dashboard?periodo=anio&modulo=equipos&estado=POR_SOPLAR&tipo_gestion=DIAGNOSTICO')->json('data.kpis.total_inventario'))
        ->toBe(1);
});

it('exporta la bitácora con los mismos filtros cruzados que la pantalla', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    $portatil = crearDashboardPortatil($admin, 'COMPLETADO', 'FUNCIONAL');
    crearDashboardPortatil($admin, 'COMPLETADO', 'NOVEDAD');
    $cpu = crearDashboardCpu($admin, 'COMPLETADO', 'DIAGNOSTICO');

    Sanctum::actingAs($admin);

    $respuesta = $this->get('/api/dashboard/exportar?periodo=anio&modulo=portatiles&tipo_gestion=FUNCIONAL')->assertOk();

    $hoja = IOFactory::load($respuesta->getFile()->getPathname())->getActiveSheet();
    $filas = $hoja->rangeToArray('A2:L'.$hoja->getHighestRow());
    $placas = array_map(fn (array $fila) => $fila[2] ?? '', $filas);

    expect($placas)->toBe([$portatil->placa_id]);
    expect($placas)->not->toContain($cpu->placa_id);
});

it('respeta dashboard.ver_solo_propio con filtros cruzados activos', function () {
    $a = User::factory()->create(['name' => 'Analista A']);
    $a->givePermissionTo('dashboard.ver_solo_propio');

    $b = User::factory()->create(['name' => 'Analista B']);

    crearDashboardPortatil($a, 'COMPLETADO', 'FUNCIONAL');
    crearDashboardCpu($a, 'COMPLETADO', 'DIAGNOSTICO');
    crearDashboardPortatil($b, 'COMPLETADO', 'FUNCIONAL');
    crearDashboardCpu($b, 'COMPLETADO', 'DIAGNOSTICO');

    Sanctum::actingAs($a);

    $respuesta = $this->getJson('/api/dashboard?periodo=anio&modulo=portatiles&tipo_gestion=FUNCIONAL')->assertOk();

    expect($respuesta->json('data.solo_propio'))->toBeTrue();
    expect($respuesta->json('data.kpis.total_inventario'))->toBe(1);

    $analistas = collect($respuesta->json('data.productividad.por_analista'))->pluck('analista_id')->all();
    expect($analistas)->toBe([$a->id]);
});

it('expone ingresos_por_mes con los 12 meses y solo cuenta activos formalmente recibidos', function () {
    $admin = User::factory()->create(['name' => 'Administrador']);
    $admin->assignRole('admin');
    $admin->givePermissionTo('dashboard.ver_solo_propio');

    $anio = now()->year;

    // Recibidos en meses concretos del año en curso.
    crearIngresoRecibido($admin, Carbon::create($anio, 2, 10, 9, 0, 0));
    crearIngresoRecibido($admin, Carbon::create($anio, 2, 20, 9, 0, 0));
    crearIngresoRecibido($admin, Carbon::create($anio, 7, 1, 9, 0, 0));

    // No recibidos: sin num_traslado.
    InventarioGeneral::factory()->create([
        'num_traslado' => null,
        'analista_intervencion' => $admin->id,
    ]);

    // No recibido: viaja en un traslado aún ABIERTO.
    crearIngresoAbierto($admin);

    Sanctum::actingAs($admin);

    $serie = $this->getJson('/api/dashboard?periodo=anio')->assertOk()->json('data.ingresos_por_mes');

    // 1. Siempre 12 posiciones (Ene → Dic).
    expect($serie)->toHaveCount(12);
    expect(array_map(fn (array $mes) => $mes['label'], $serie))->toBe([
        'Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic',
    ]);
    expect(array_map(fn (array $mes) => $mes['mes'], $serie))->toBe(range(1, 12));

    $totales = collect($serie)->keyBy('mes');

    // 2. Cada activo recibido se contabiliza exactamente en su mes; el resto en 0.
    expect($totales[2]['total'])->toBe(2);
    expect($totales[7]['total'])->toBe(1);
    expect(collect($serie)->whereNotIn('mes', [2, 7])->pluck('total')->all())->toBe(
        array_fill(0, 10, 0),
    );

    // 3. El acumulado anual coincide solo con los 3 recibidos (los no recibidos no cuentan).
    expect(collect($serie)->sum('total'))->toBe(3);
});
