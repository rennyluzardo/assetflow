import { useState } from 'react'
import { useAuth } from '@/features/auth/AuthContext'
import { ESTADO_LABELS } from '@/constants/equipos'
import type { EstadoEquipo } from '@/constants/equipos'
import { cn } from '@/lib/cn'
import { descargarBitacoraXlsx, useDashboard } from './api'
import {
  ESTADOS_POR_MODULO,
  TIPOS_GESTION_POR_MODULO,
  estadosParaModulo,
  gestionLabel,
  tiposGestionParaModulo,
} from './catalogos'
import { DashboardCard } from './components/DashboardCard'
import { DesgloseGestionCard } from './components/DesgloseGestionCard'
import { DistribucionEstadosChart } from './components/DistribucionEstadosChart'
import { IngresosMensualesChart } from './components/IngresosMensualesChart'
import { ProductividadAnalistaChart } from './components/ProductividadAnalistaChart'
import { ProductividadEstacionChart } from './components/ProductividadEstacionChart'
import type {
  DashboardParams,
  ModuloDashboard,
  PeriodoDashboard,
  SlaResumen,
} from './types'

const PERIODOS: ReadonlyArray<{ value: PeriodoDashboard; label: string }> = [
  { value: 'hoy', label: 'Hoy' },
  { value: 'semana', label: 'Semana' },
  { value: 'mes', label: 'Mes' },
  { value: 'anio', label: 'Año' },
]

const ESTACIONES: ReadonlyArray<{ value: ModuloDashboard | ''; label: string }> = [
  { value: '', label: 'Todas las estaciones' },
  { value: 'equipos', label: 'Diagnóstico CPU' },
  { value: 'soplado', label: 'Soplado' },
  { value: 'portatiles', label: 'Portátiles' },
]

const PERIODO_LABEL: Record<PeriodoDashboard, string> = {
  hoy: 'hoy',
  semana: 'esta semana',
  mes: 'este mes',
  anio: 'este año',
}

function KpiCard({
  titulo,
  valor,
  sub,
  tono = 'slate',
}: {
  titulo: string
  valor: string | number
  sub?: string
  tono?: 'slate' | 'verde' | 'ambar'
}) {
  const valorTono = {
    slate: 'text-slate-900',
    verde: 'text-estado-verde-ink',
    ambar: 'text-estado-ambar-ink',
  }[tono]

  return (
    <DashboardCard className="p-5">
      <p className="text-xs font-medium uppercase tracking-wide text-slate-400">{titulo}</p>
      <p className={cn('mt-2 font-mono text-3xl font-semibold tabular-nums', valorTono)}>
        {valor}
      </p>
      {sub && <p className="mt-1 text-xs text-slate-500">{sub}</p>}
    </DashboardCard>
  )
}

/** Etiqueta de bono por cumplimiento de meta (>=83% / >=85% / >=87%). */
function BonoBadge({ bono }: { bono: number }) {
  if (bono <= 0) {
    return (
      <span className="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[11px] font-medium text-slate-500">
        Sin bono
      </span>
    )
  }

  return (
    <span className="rounded-full border border-estado-verde-line bg-estado-verde px-2 py-0.5 text-[11px] font-semibold text-estado-verde-ink">
      Bono {bono}%
    </span>
  )
}

/** Cumplimiento de SLA en formato compacto "dentro/total (X%)". */
function SlaMini({ sla }: { sla: SlaResumen }) {
  return (
    <span className="font-mono text-[11px] text-slate-400">
      SLA {sla.dentro}/{sla.total}
    </span>
  )
}

/** Panel de control operativo: KPIs, distribución por estado y productividad. */
export function DashboardScreen() {
  const { session, hasPermission } = useAuth()
  const [periodo, setPeriodo] = useState<PeriodoDashboard>('hoy')
  const [modulo, setModulo] = useState<ModuloDashboard | ''>('')
  const [estado, setEstado] = useState('')
  const [tipoGestion, setTipoGestion] = useState('')
  const [fechaInicio, setFechaInicio] = useState('')
  const [fechaFin, setFechaFin] = useState('')
  const [exportando, setExportando] = useState(false)
  const [errorExportar, setErrorExportar] = useState<string | null>(null)

  const fechasValidas = fechaInicio !== '' && fechaFin !== '' && fechaFin >= fechaInicio
  const params: DashboardParams = {
    periodo,
    ...(modulo ? { modulo } : {}),
    ...(estado ? { estado } : {}),
    ...(tipoGestion ? { tipo_gestion: tipoGestion } : {}),
    ...(fechasValidas ? { fecha_inicio: fechaInicio, fecha_fin: fechaFin } : {}),
  }
  const { data, isLoading, isError } = useDashboard(params)

  const esAdmin = session?.roles.includes('admin') ?? false
  const soloPropio = data?.solo_propio ?? (hasPermission('dashboard.ver_solo_propio') && !esAdmin)

  const cambiarModulo = (nuevo: ModuloDashboard | '') => {
    setModulo(nuevo)
    // Cascada: limpia el estado/tipo de gestión si ya no aplica al nuevo módulo.
    if (estado && nuevo && !ESTADOS_POR_MODULO[nuevo].includes(estado)) setEstado('')
    if (tipoGestion && (!nuevo || !TIPOS_GESTION_POR_MODULO[nuevo].includes(tipoGestion))) {
      setTipoGestion('')
    }
  }

  const toggleEstado = (valor: string) => {
    setEstado((prev) => (prev === valor ? '' : valor))
  }

  const hayFiltrosActivos =
    modulo !== '' || estado !== '' || tipoGestion !== '' || fechaInicio !== '' || fechaFin !== ''

  const limpiarFiltros = () => {
    setModulo('')
    setEstado('')
    setTipoGestion('')
    setFechaInicio('')
    setFechaFin('')
  }

  const estadosDisponibles = estadosParaModulo(modulo, data?.catalogos)
  const tiposDisponibles = tiposGestionParaModulo(modulo, data?.catalogos)

  const exportar = async () => {
    if (fechaInicio !== '' && fechaFin !== '' && fechaFin < fechaInicio) {
      setErrorExportar('La fecha «Hasta» debe ser mayor o igual a la fecha «Desde».')
      return
    }
    setExportando(true)
    setErrorExportar(null)
    try {
      await descargarBitacoraXlsx(params)
    } catch (err) {
      setErrorExportar(err instanceof Error ? err.message : 'No se pudo exportar la bitácora.')
    } finally {
      setExportando(false)
    }
  }

  return (
    <div className="flex flex-col gap-6 p-6">
      <header className="sticky top-0 z-50 -mx-6 -mt-6 flex h-16 items-center justify-between gap-4 border-b border-line bg-slate-50/95 px-6 backdrop-blur-sm">
        <div className="min-w-0">
          <h1 className="truncate text-xl font-semibold tracking-tight text-slate-900 sm:text-2xl">
            Dashboard de Control Operativo
          </h1>
          <p className="hidden truncate text-xs text-slate-500 sm:block">
            Productividad del taller {esAdmin ? '(vista global)' : '(vista personal)'}.
          </p>
        </div>
        {data && (
          <p className="hidden shrink-0 text-sm text-slate-500 sm:block">
            Total inventario: <span className="font-mono">{data.kpis.total_inventario}</span>
          </p>
        )}
      </header>

      {soloPropio && (
        <div className="inline-flex w-fit items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-medium text-amber-700">
          Vista personal de productividad
        </div>
      )}

      <div className="sticky top-16 z-40 -mx-6 bg-slate-50/95 px-6 py-3 backdrop-blur-sm">
        <section className="mx-auto flex w-full max-w-7xl flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-surface p-3 shadow-sm">
          <div className="flex rounded-md border border-line p-0.5">
            {PERIODOS.map((p) => (
              <button
                key={p.value}
                type="button"
                onClick={() => setPeriodo(p.value)}
                className={cn(
                  'rounded px-3 py-1.5 text-sm font-medium transition-colors',
                  periodo === p.value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900',
                )}
              >
                {p.label}
              </button>
            ))}
          </div>

          <select
            aria-label="Filtro de módulo"
            value={modulo}
            onChange={(event) => cambiarModulo(event.target.value as ModuloDashboard | '')}
            className="rounded-md border border-line bg-surface px-3 py-2 text-sm text-slate-700 outline-none transition-colors focus:border-slate-400"
          >
            {ESTACIONES.map((e) => (
              <option key={e.value} value={e.value}>
                {e.label}
              </option>
            ))}
          </select>

          <select
            aria-label="Filtro de estado"
            value={estado}
            onChange={(event) => setEstado(event.target.value)}
            className="rounded-md border border-line bg-surface px-3 py-2 text-sm text-slate-700 outline-none transition-colors focus:border-slate-400"
          >
            <option value="">Todos los estados</option>
            {estadosDisponibles.map((valor) => (
              <option key={valor} value={valor}>
                {ESTADO_LABELS[valor as EstadoEquipo] ?? valor}
              </option>
            ))}
          </select>

          <select
            aria-label="Filtro de tipo de gestión o clasificación"
            value={tipoGestion}
            onChange={(event) => setTipoGestion(event.target.value)}
            disabled={modulo === ''}
            className="rounded-md border border-line bg-surface px-3 py-2 text-sm text-slate-700 outline-none transition-colors focus:border-slate-400 disabled:cursor-not-allowed disabled:opacity-50"
          >
            <option value="">Todas las gestiones</option>
            {tiposDisponibles.map((valor) => (
              <option key={valor} value={valor}>
                {gestionLabel(valor)}
              </option>
            ))}
          </select>

          <div className="flex items-center gap-2">
            <label htmlFor="dashboard-fecha-inicio" className="text-sm text-slate-500">
              Desde
            </label>
            <input
              id="dashboard-fecha-inicio"
              type="date"
              value={fechaInicio}
              onChange={(event) => setFechaInicio(event.target.value)}
              className="rounded-md border border-line bg-surface px-2 py-1.5 text-sm text-slate-700 outline-none transition-colors focus:border-slate-400"
            />
            <label htmlFor="dashboard-fecha-fin" className="text-sm text-slate-500">
              Hasta
            </label>
            <input
              id="dashboard-fecha-fin"
              type="date"
              value={fechaFin}
              onChange={(event) => setFechaFin(event.target.value)}
              className="rounded-md border border-line bg-surface px-2 py-1.5 text-sm text-slate-700 outline-none transition-colors focus:border-slate-400"
            />
          </div>

          <div className="ml-auto flex items-center gap-2">
            {hayFiltrosActivos && (
              <button
                type="button"
                onClick={limpiarFiltros}
                className="rounded-md px-3 py-2 text-sm font-medium text-slate-500 transition-colors hover:text-slate-900"
              >
                Limpiar filtros
              </button>
            )}
            <button
              type="button"
              disabled={exportando}
              onClick={() => void exportar()}
              className="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-40"
            >
              {exportando ? 'Exportando…' : 'Exportar Bitácora (.XLSX)'}
            </button>
          </div>
        </section>
      </div>

      {errorExportar && (
        <p className="text-sm text-estado-terracota-ink">{errorExportar}</p>
      )}

      {isError && (
        <div className="mx-auto w-full max-w-7xl rounded-lg border border-line bg-surface p-6 text-center text-sm text-slate-500">
          No se pudieron cargar las métricas del dashboard.
        </div>
      )}

      {isLoading && !data && (
        <div className="mx-auto w-full max-w-7xl rounded-lg border border-line bg-surface p-6 text-center text-sm text-slate-400">
          Cargando métricas…
        </div>
      )}

      {data && (
        <>
          <section className="mx-auto grid w-full max-w-7xl grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <KpiCard
              titulo="Total procesados"
              valor={data.kpis.intervenciones_periodo}
              sub={`intervenciones ${PERIODO_LABEL[data.periodo]}`}
            />
            <KpiCard titulo="Cerrados" valor={data.kpis.cerrados} sub="flujos cerrados" tono="verde" />
            <KpiCard
              titulo="En tránsito"
              valor={data.kpis.en_transito}
              sub="cuellos de botella"
              tono="ambar"
            />
            <KpiCard
              titulo="Meta diaria"
              valor={data.meta_diaria}
              sub="intervenciones por técnico/día"
            />
          </section>

          <section className="mx-auto w-full max-w-7xl">
            <IngresosMensualesChart data={data.ingresos_por_mes} />
          </section>

          <DashboardCard className="mx-auto w-full max-w-7xl p-5">
            <div className="flex flex-wrap items-center justify-between gap-4">
              <div>
                <h2 className="text-sm font-semibold text-slate-700">Meta y bonos del periodo</h2>
                <p className="mt-1 text-xs text-slate-500">
                  {data.productividad.global.total} / {data.productividad.global.meta} intervenciones ·{' '}
                  {data.productividad.global.porcentaje}% de cumplimiento
                </p>
              </div>
              <div className="flex items-center gap-4">
                <SlaMini sla={data.productividad.global.sla} />
                <BonoBadge bono={data.productividad.global.bono} />
              </div>
            </div>
            <div className="mt-3 h-2.5 w-full overflow-hidden rounded-full bg-muted">
              <div
                className={cn(
                  'h-full rounded-full transition-all',
                  data.productividad.global.bono > 0 ? 'bg-estado-verde-line' : 'bg-slate-400',
                )}
                style={{ width: `${Math.min(100, Math.max(0, data.productividad.global.porcentaje))}%` }}
              />
            </div>
            <p className="mt-2 text-xs text-slate-400">
              Escalera de bonos: ≥83% → 5% · ≥85% → 10% · ≥87% → 15% (SLA máx.{' '}
              {data.sla_dias} días).
            </p>
          </DashboardCard>

          <section className="mx-auto grid w-full max-w-7xl grid-cols-1 gap-6 lg:grid-cols-2">
            <DistribucionEstadosChart
              data={data.conteo_por_estado.map((item) => ({
                name: ESTADO_LABELS[item.estado as EstadoEquipo] ?? item.estado,
                estado: item.estado,
                value: item.total,
              }))}
              estadoSeleccionado={estado || null}
              onToggleEstado={toggleEstado}
            />

            <ProductividadEstacionChart estaciones={data.productividad.por_estacion} />
          </section>

          <section className="mx-auto w-full max-w-7xl">
            <DesgloseGestionCard datos={data.desglose_por_gestion} />
          </section>

          <section className="mx-auto w-full max-w-7xl">
            <ProductividadAnalistaChart
              analistas={data.productividad.por_analista}
              metaDiaria={data.meta_diaria}
            />
          </section>
        </>
      )}
    </div>
  )
}
