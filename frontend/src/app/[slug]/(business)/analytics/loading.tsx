export default function Loading() {
  return <div role="status" aria-label="Loading analytics" className="grid gap-4 motion-safe:animate-pulse md:grid-cols-3">
    <div className="h-72 rounded-3xl bg-brand/20 md:col-span-2"/>
    <div className="rounded-3xl bg-panel p-6">
      {[1,2,3].map(i=><div key={i} className="my-5 h-7 rounded-lg bg-ink/10"/>)}
    </div>
    <div className="h-36 rounded-3xl bg-panel md:col-span-3"/>
  </div>
}
