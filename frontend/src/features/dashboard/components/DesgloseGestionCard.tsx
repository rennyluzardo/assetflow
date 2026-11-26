import { DashboardCard } from './DashboardCard'
import type { DesgloseGestion } from '../types'

interface Props {
  datos: ReadonlyArray<DesgloseGestion>
}

/** Tonos que armonizan con la dona de estados y las barras de estación. */
const COLORES_GESTION: Record<string, string> = {
  FUNCIONAL: '#10b981', // emerald-500
  NOVEDAD: '#f59e0b', // amber-500
  GARANTIA: '#6366f1', // indigo-500
  INTERVENCION: '#0ea5e9', // sky-500
  BAJA: '#ef4444', // red-500
  DIAGNOSTICO: '#84cc16', // lime-500
}

const COLOR_FALLBACK = '#94a3b8' // slate-400

/**
 * Resumen por tipo de gestión (CPUs/soplado) y clasificación (portátiles).
 * Refleja exactamente el mismo corte de filtros que el resto del dashboard.
 */
export function DesgloseGestionCard({ datos }: Props) {
  const items = datos.filter((d) => d.total > 0)

  if (items.length === 0) {
    return (
      <DashboardCard className="p-5">
        <h2 className="text-sm font-semibold text-slate-700">Tipo de gestión / Clasificación</h2>
        <p className="mt-4 text-sm text-slate-400">
          Sin registros para el corte seleccionado.
        </p>
      </DashboardCard>
    )
  }

  const total = items.reduce((suma, d) => suma + d.total, 0)

  return (
    <DashboardCard className="p-5">
      <div className="flex items-baseline justify-between gap-3">
        <h2 className="text-sm font-semibold text-slate-700">Tipo de gestión / Clasificación</h2>
        <span className="font-mono text-xs text-slate-400">{total} registros</span>
      </div>

      <ul className="mt-4 space-y-2.5">
        {items.map((d) => {
          const color = COLORES_GESTION[d.tipo] ?? COLOR_FALLBACK
          const porcentaje = total > 0 ? Math.round((d.total / total) * 100) : 0

          return (
            <li key={d.tipo} className="flex items-center gap-3 text-xs">
              <span
                className="h-2.5 w-2.5 shrink-0 rounded-full"
                style={{ backgroundColor: color }}
              />
              <span className="w-32 shrink-0 truncate text-slate-600">{d.label}</span>
              <div className="h-2 min-w-0 flex-1 overflow-hidden rounded-full bg-muted">
                <div
                  className="h-full rounded-full"
                  style={{ width: `${porcentaje}%`, backgroundColor: color }}
                />
              </div>
              <span className="w-10 shrink-0 text-right font-mono text-slate-900">
                {d.total}
              </span>
            </li>
          )
        })}
      </ul>
    </DashboardCard>
  )
}
