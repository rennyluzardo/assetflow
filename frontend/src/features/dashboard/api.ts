import { useQuery } from '@tanstack/react-query'
import { api, getToken } from '@/lib/api'
import type { DashboardParams, DashboardResponse } from './types'

/** Métricas de control operativo (refetch al cambiar periodo/estación). */
export function useDashboard(params: DashboardParams) {
  return useQuery<DashboardResponse>({
    queryKey: ['dashboard', params],
    queryFn: () => api.dashboard(params),
  })
}

/**
 * Descarga la bitácora `.xlsx` con el header `Authorization: Bearer` y la
 * guarda como archivo. La API de descarga no es JSON, así que se usa `fetch`.
 */
export async function descargarBitacoraXlsx(params: DashboardParams): Promise<void> {
  const query = new URLSearchParams()
  if (params.periodo) query.set('periodo', params.periodo)
  if (params.modulo) query.set('modulo', params.modulo)
  if (params.tipo_equipo) query.set('tipo_equipo', params.tipo_equipo)
  if (params.estado) query.set('estado', params.estado)
  if (params.tipo_gestion) query.set('tipo_gestion', params.tipo_gestion)
  if (params.fecha_inicio) query.set('fecha_inicio', params.fecha_inicio)
  if (params.fecha_fin) query.set('fecha_fin', params.fecha_fin)
  const qs = query.toString()

  const token = getToken()
  const res = await fetch(`/api/dashboard/exportar${qs ? `?${qs}` : ''}`, {
    headers: {
      Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
  })

  if (!res.ok) throw new Error('No se pudo exportar la bitácora.')

  const blob = await res.blob()
  const url = URL.createObjectURL(blob)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = 'bitacora.xlsx'
  document.body.appendChild(enlace)
  enlace.click()
  enlace.remove()
  URL.revokeObjectURL(url)
}
