'use client';
import { AreaChart, Area, XAxis, YAxis, CartesianGrid, Tooltip, ResponsiveContainer } from 'recharts';

interface TrendChartProps {
  data: object[];
  hero?: boolean;
  dataKey: string;
  dataKeySecondary?: string;
  xAxisKey: string;
  height?: number;
  formatTooltip?: (value: number) => string;
}

export function TrendChart({ data, dataKey, dataKeySecondary, xAxisKey, height = 300, hero = false, formatTooltip }: TrendChartProps) {
  const ink = hero ? 'var(--on-brand)' : 'var(--ink-soft)';
  const line = hero ? ink : 'var(--brand)';
  return (
    <div style={{ height: `${height}px` }} className="w-full">
      <ResponsiveContainer width="100%" height="100%">
        <AreaChart data={data} margin={{ top: 10, right: hero ? 16 : 0, left: hero ? 16 : -20, bottom: 0 }}>
          <defs>
            <linearGradient id="colorValue" x1="0" y1="0" x2="0" y2="1">
              <stop offset="5%" stopColor={line} stopOpacity={0.3}/>
              <stop offset="95%" stopColor={line} stopOpacity={0}/>
            </linearGradient>
            {dataKeySecondary && (
              <linearGradient id="colorValueSecondary" x1="0" y1="0" x2="0" y2="1">
                <stop offset="5%" stopColor="var(--brand-2)" stopOpacity={0.3}/>
                <stop offset="95%" stopColor="var(--brand-2)" stopOpacity={0}/>
              </linearGradient>
            )}
          </defs>
          <CartesianGrid strokeDasharray="3 3" stroke={ink} strokeOpacity={0.18} vertical={false} />
          <XAxis
            dataKey={xAxisKey}
            stroke={ink}
            tick={{ fill: ink, fontSize: 12 }}
            tickLine={false}
            axisLine={false}
            interval="preserveStartEnd" minTickGap={32} dy={6}
          />
          <YAxis hide={hero}
            stroke={ink}
            tick={{ fill: ink, fontSize: 12 }}
            tickLine={false}
            axisLine={false}
            tickFormatter={(value) => value >= 1000 ? `${(value/1000).toFixed(0)}k` : value}
          />
          <Tooltip
            contentStyle={{
              backgroundColor: 'var(--panel)',
              borderRadius: '12px',
              border: '1px solid var(--edge)',
              backdropFilter: 'blur(12px)',
              color: 'var(--ink)'
            }}
            itemStyle={{ color: 'var(--ink)' }}
            formatter={value => [formatTooltip ? formatTooltip(Number(value)) : String(value), '']}
            labelStyle={{ color: 'var(--ink-soft)', marginBottom: '4px' }}
          />
          <Area
            type="monotone"
            dataKey={dataKey}
            stroke={line}
            strokeWidth={2}
            fillOpacity={1}
            fill="url(#colorValue)"
            dot={hero && data.length === 1}
            name="Gross"
          />
          {dataKeySecondary && (
            <Area
              type="monotone"
              dataKey={dataKeySecondary}
              stroke="var(--brand-2)"
              strokeWidth={2}
              fillOpacity={1}
              fill="url(#colorValueSecondary)"
              name="Net"
            />
          )}
        </AreaChart>
      </ResponsiveContainer>
    </div>
  );
}
