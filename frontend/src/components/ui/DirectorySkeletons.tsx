import { LoadingSkeleton } from './LoadingSkeleton';

export function StaffSkeleton({cardsOnly=false}:{cardsOnly?:boolean}){
  return <div role="status" aria-busy="true" className="space-y-4">
    <span className="sr-only">Loading team…</span>
    {!cardsOnly&&<><div className="flex justify-between"><LoadingSkeleton className="h-8 w-32"/><LoadingSkeleton className="h-11 w-28"/></div>
      <LoadingSkeleton className="h-[52px] w-full rounded-[18px]"/></>}
    <div className="grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-3">
      {[0,1,2,3].map(i=><div key={i} className="flex items-center gap-3 rounded-[20px] bg-panel px-4 py-3.5">
        <LoadingSkeleton className="size-12 rounded-full"/>
        <div className="space-y-2">
          <LoadingSkeleton className="h-4 w-28"/><LoadingSkeleton className="h-3 w-20"/>
          <LoadingSkeleton className="h-3 w-24"/>
        </div>
      </div>)}
    </div>
  </div>
}

export function ServicesSkeleton(){
  return <div role="status" aria-busy="true" className="space-y-4">
    <span className="sr-only">Loading services…</span>
    <div className="flex justify-between"><LoadingSkeleton className="h-8 w-28"/><LoadingSkeleton className="h-11 w-32"/></div>
    <div className="flex flex-col gap-4 lg:flex-row">
      <div className="flex gap-3 rounded-2xl bg-panel p-4 lg:w-[280px] lg:flex-col xl:w-[320px]">
        {[1,2,3].map(i=><LoadingSkeleton key={i} className="h-9 w-full rounded-xl"/>)}
      </div>
      <div className="flex-1 rounded-2xl bg-panel p-4">
        <LoadingSkeleton className="mb-4 h-11 w-full rounded-xl"/>
        <div className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,240px),1fr))] gap-4">
          {[1,2,3].map(i=><div key={i} className="space-y-4 rounded-2xl border border-edge p-4">
            <LoadingSkeleton className="size-11 rounded-xl"/><LoadingSkeleton className="h-4 w-2/3"/>
            <LoadingSkeleton className="h-3 w-1/2"/><LoadingSkeleton className="h-5 w-24"/>
          </div>)}
        </div>
      </div>
    </div>
  </div>
}
