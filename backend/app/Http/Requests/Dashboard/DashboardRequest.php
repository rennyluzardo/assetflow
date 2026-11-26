<?php

namespace App\Http\Requests\Dashboard;

use App\Enums\ClasificacionPortatilEnum;
use App\Enums\EstadoEquipoEnum;
use App\Enums\ModuloIntervencionEnum;
use App\Enums\TipoGestionEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class DashboardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $estados = array_map(fn (EstadoEquipoEnum $estado) => $estado->value, EstadoEquipoEnum::cases());
        $modulos = array_map(fn (ModuloIntervencionEnum $modulo) => $modulo->value, ModuloIntervencionEnum::cases());
        $gestiones = array_unique(array_merge(
            array_map(fn (TipoGestionEnum $gestion) => $gestion->value, TipoGestionEnum::cases()),
            array_map(fn (ClasificacionPortatilEnum $clasificacion) => $clasificacion->value, ClasificacionPortatilEnum::cases()),
        ));

        return [
            'periodo' => ['sometimes', 'string', Rule::in(['hoy', 'semana', 'mes', 'anio'])],
            'modulo' => ['sometimes', 'string', Rule::in($modulos)],
            'tipo_equipo' => ['sometimes', 'string', Rule::in(['CPU', 'PORTATIL'])],
            'estado' => ['sometimes', 'string', Rule::in($estados)],
            'tipo_gestion' => ['sometimes', 'string', Rule::in(array_values($gestiones))],
            'fecha_inicio' => ['sometimes', 'nullable', 'date', 'date_format:Y-m-d'],
            'fecha_fin' => ['sometimes', 'nullable', 'date', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Normaliza mayúsculas/minúsculas (y tildes del español) de los filtros de
     * texto para que la validación y la comparación contra la BD sean
     * deterministas e insensibles a la escritura del cliente.
     */
    protected function prepareForValidation(): void
    {
        foreach (['estado', 'tipo_gestion', 'tipo_equipo'] as $campo) {
            $this->normalizarCampo($campo, mayuscula: true);
        }

        // `modulo` usa los valores en minúscula del enum `ModuloIntervencionEnum`.
        $this->normalizarCampo('modulo', mayuscula: false);
    }

    private function normalizarCampo(string $campo, bool $mayuscula): void
    {
        if (! $this->has($campo) || ! is_string($this->input($campo))) {
            return;
        }

        $valor = trim($this->input($campo));
        if ($valor === '') {
            return;
        }

        $valor = $mayuscula ? mb_strtoupper($valor, 'UTF-8') : mb_strtolower($valor, 'UTF-8');

        $valor = strtr($valor, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        $this->merge([$campo => $valor]);
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $inicio = $this->input('fecha_inicio');
            $fin = $this->input('fecha_fin');

            if ($inicio && $fin && Carbon::parse($fin)->lt(Carbon::parse($inicio))) {
                $validator->errors()->add(
                    'fecha_fin',
                    'La fecha "hasta" debe ser mayor o igual a la fecha "desde".',
                );
            }
        });
    }

    public function periodo(): string
    {
        return $this->validated()['periodo'] ?? 'hoy';
    }

    public function fechaInicio(): ?Carbon
    {
        $valor = $this->validated('fecha_inicio');

        return $valor ? Carbon::parse($valor) : null;
    }

    public function fechaFin(): ?Carbon
    {
        $valor = $this->validated('fecha_fin');

        return $valor ? Carbon::parse($valor) : null;
    }
}
