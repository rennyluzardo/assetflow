import {
  Bar,
  BarChart,
  CartesianGrid,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'
import { DashboardCard } from './DashboardCard'
import type { IngresoMensual } from '../types'

/** Tabla equivalente para lectores de pantalla (la serie no depende del color). */
function TablaIngresos({ data }: { data: IngresoMensual[] }) {
  return (
    <table className="sr-only">
      <caption>Total de equipos ingresados por mes</caption>
      <thead>
        <tr>
          <th scope="col">Mes</th>
          <th scope="col">Equipos ingresados</th>
        </tr>
      </thead>
      <tbody>
        {data.map((item) => (
          <tr key={item.mes}>
            <th scope="row">{item.label}</th>
            <td>{item.total}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

/** Barras mensuales de equipos formalmente recibidos en el taller. */
export function IngresosMensualesChart({ data }: { data: IngresoMensual[] }) {
  const total = data.reduce((suma, item) => suma + item.total, 0)

  return (
    <DashboardCard className="flex flex-col p-5">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <div>
          <h2 className="text-sm font-semibold text-slate-700">Total ingresados por mes</h2>
          <p className="mt-1 text-xs text-slate-500">
            Equipos formalmente recibidos en el taller, por mes del año.
          </p>
        </div>
        <span className="font-mono text-xs text-slate-400">{total} equipos</span>
      </div>

      {total === 0 ? (
        <p className="mt-4 text-sm text-slate-400">Sin ingresos registrados en el año.</p>
      ) : (
        <div
          aria-label="Gráfico de barras con el total de equipos ingresados por mes"
          className="mt-4 w-full"
          role="img"
        >
          <ResponsiveContainer height={300} width="100%">
            <BarChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: -8 }}>
              <CartesianGrid stroke="#e2e8f0" vertical={false} />
              <XAxis
                axisLine={{ stroke: '#e2e8f0' }}
                dataKey="label"
                dy={6}
                tick={{ fill: '#64748b', fontSize: 12 }}
                tickLine={false}
              />
              <YAxis
                allowDecimals={false}
                axisLine={false}
                tick={{ fill: '#64748b', fontSize: 12 }}
                tickLine={false}
                width={44}
              />
              <Tooltip
                cursor={{ fill: '#f1f5f9' }}
                contentStyle={{
                  background: '#ffffff',
                  border: '1px solid #e2e8f0',
                  borderRadius: 8,
                  boxShadow: '0 4px 12px rgba(15, 23, 42, 0.08)',
                  fontSize: 12,
                }}
                formatter={(value) => [
                  `${Number(value).toLocaleString('es-VE')} equipos`,
                  'Ingresados',
                ]}
              />
              <Bar
                dataKey="total"
                fill="#2563eb"
                maxBarSize={24}
                name="Ingresados"
                radius={[4, 4, 0, 0]}
              />
            </BarChart>
          </ResponsiveContainer>
        </div>
      )}

      <TablaIngresos data={data} />
    </DashboardCard>
  )
}
