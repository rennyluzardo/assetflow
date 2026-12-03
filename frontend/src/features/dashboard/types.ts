export type PeriodoDashboard = 'hoy' | 'semana' | 'mes' | 'anio'
export type ModuloDashboard = 'equipos' | 'soplado' | 'portatiles'
export type TipoEquipoDashboard = 'CPU' | 'PORTATIL'

export interface DashboardKpis {
  total_inventario: number
  cerrados: number
  en_transito: number
  intervenciones_periodo: number
}

export interface ConteoEstado {
  estado: string
  total: number
}

/** Punto mensual de la serie «Total ingresados por mes» (Ene→Dic, siempre 12). */
export interface IngresoMensual {
  mes: number
  label: string
  total: number
}

export interface DesgloseGestion {
  tipo: string
  label: string
  total: number
}

/** Catálogos de filtros derivados del esquema real (espejo del backend). */
export interface DashboardCatalogos {
  modulos: ModuloDashboard[]
  estados: string[]
  estados_por_modulo: Record<ModuloDashboard, string[]>
  tipos_gestion_por_modulo: Record<ModuloDashboard, string[]>
}

/** Resumen de cumplimiento del SLA (fecha_cargue -> fecha_intervencion <= 4 días). */
export interface SlaResumen {
  dentro: number
  total: number
  porcentaje: number
}

export interface ProductividadAnalista {
  analista_id: number
  nombre: string
  total: number
  meta: number
  porcentaje: number
  bono: number
  sla: SlaResumen
}

export interface ProductividadGlobal {
  total: number
  meta: number
  porcentaje: number
  bono: number
  sla: SlaResumen
}

export interface ProductividadEstacion {
  estacion: string
  label: string
  total: number
}

/** Respuesta de `GET /api/dashboard`. */
export interface DashboardResponse {
  periodo: PeriodoDashboard
  desde: string
  hasta: string
  dias: number
  meta_diaria: number
  sla_dias: number
  solo_propio: boolean
  catalogos: DashboardCatalogos
  kpis: DashboardKpis
  ingresos_por_mes: IngresoMensual[]
  conteo_por_estado: ConteoEstado[]
  desglose_por_gestion: DesgloseGestion[]
  productividad: {
    global: ProductividadGlobal
    por_analista: ProductividadAnalista[]
    por_estacion: ProductividadEstacion[]
  }
}

/** Parámetros de consulta del dashboard. */
export interface DashboardParams {
  periodo?: PeriodoDashboard
  modulo?: ModuloDashboard
  tipo_equipo?: TipoEquipoDashboard
  estado?: string
  tipo_gestion?: string
  fecha_inicio?: string
  fecha_fin?: string
}
