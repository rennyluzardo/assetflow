import {
  CLASIFICACION_LABELS,
  ESTADOS,
  TIPO_GESTION_LABELS,
} from '@/constants/equipos'
import type { DashboardCatalogos, ModuloDashboard } from './types'

/**
 * Espejo local de los catálogos que el backend expone en `catalogos`. Se usa
 * como fallback mientras la respuesta no ha llegado y para el saneo en cascada
 * (que no puede depender de datos asíncronos). Mantener en sincronía con
 * `DashboardService::catalogos()`.
 */
export const ESTADOS_POR_MODULO: Record<ModuloDashboard, readonly string[]> = {
  equipos: ['POR_SOPLAR', 'PENDIENTE_GARANTIA', 'POR_REACONDICIONAR', 'COMPLETADO', 'INTERVENIDO', 'BAJA_NO_SIRVE'],
  soplado: ['POR_SOPLAR', 'PENDIENTE_GARANTIA', 'POR_REACONDICIONAR', 'COMPLETADO', 'INTERVENIDO', 'BAJA_NO_SIRVE'],
  portatiles: ['PENDIENTE_GARANTIA', 'POR_REACONDICIONAR', 'COMPLETADO', 'INTERVENIDO', 'REPOTENCIADO', 'BAJA_NO_SIRVE'],
}

export const TIPOS_GESTION_POR_MODULO: Record<ModuloDashboard, readonly string[]> = {
  equipos: ['NOVEDAD', 'DIAGNOSTICO', 'INTERVENCION', 'BAJA'],
  soplado: ['NOVEDAD', 'DIAGNOSTICO', 'INTERVENCION', 'BAJA'],
  portatiles: ['FUNCIONAL', 'NOVEDAD', 'GARANTIA', 'INTERVENCION', 'BAJA'],
}

/** Etiqueta unificada para tipo de gestión (CPUs) y clasificación (portátiles). */
export const GESTION_LABELS: Record<string, string> = {
  ...TIPO_GESTION_LABELS,
  ...CLASIFICACION_LABELS,
}

export function estadosParaModulo(
  modulo: ModuloDashboard | '',
  catalogos?: DashboardCatalogos | null,
): readonly string[] {
  if (!modulo) return catalogos?.estados ?? ESTADOS
  return catalogos?.estados_por_modulo[modulo] ?? ESTADOS_POR_MODULO[modulo] ?? ESTADOS
}

export function tiposGestionParaModulo(
  modulo: ModuloDashboard | '',
  catalogos?: DashboardCatalogos | null,
): readonly string[] {
  if (!modulo) return []
  return catalogos?.tipos_gestion_por_modulo[modulo] ?? TIPOS_GESTION_POR_MODULO[modulo] ?? []
}

export function gestionLabel(tipo: string): string {
  return GESTION_LABELS[tipo] ?? tipo
}
