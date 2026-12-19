'use client';

import { WorkspaceSheet } from '@/components/ui/WorkspaceSheets';
import { Button } from '@/components/ui/button';
import { appearance, type Method } from './channels';
import { money, type Transaction } from './records';
import { useState } from 'react';
import { RoundedInput } from '@/components/ui/WorkspaceSheets';

type Props={view:()=>void;zone?:string;save:(data:{display_name:string;is_primary?:boolean})=>Promise<void>;channel:Method;transactions?:Transaction[];onClose:()=>void;sale:()=>void};
export default function ChannelDrawer({channel,transactions,onClose,sale,zone,view,save}:Props) {
  const {Icon,style}=appearance(channel.provider);
  const [name,setName]=useState(channel.display_name);
  const [primary,setPrimary]=useState(false);
  const [busy,setBusy]=useState(false);
  const [failed,setFailed]=useState(false);
  const pendingCount = transactions?.filter((tx: Transaction) => tx.status === 'pending').length;
  const failedCount = transactions?.filter((tx: Transaction) => tx.status === 'failed').length;

  const isCash = channel.provider === 'cash';
  const isDigital = !isCash;


  return <WorkspaceSheet title={channel.display_name} close={onClose} footer={<div className="grid gap-2">
    {channel.can_manage && <Button disabled={busy || !name.trim() || (!primary && name.trim()===channel.display_name)} onClick={async()=>{
      setBusy(true);setFailed(false);
      try {await save({display_name:name.trim(),...(primary?{is_primary:true}:{})});onClose()}
      catch {setFailed(true)} finally {setBusy(false)}
    }}>{busy?'Saving…':'Save changes'}</Button>}
    {isCash && <Button onClick={()=>{onClose();sale()}}>Record cash payment</Button>}
    <Button variant="ghost" onClick={()=>{view();onClose();requestAnimationFrame(()=>document.getElementById('payment-ledger')?.focus())}}>View transactions</Button>
  </div>}>
    <div style={style} className="space-y-2 rounded-3xl p-5">
      <Icon/><p className="capitalize">{channel.type.replaceAll('_',' ')}</p>
      {channel.account_identifier && <p className="break-all text-sm">{channel.account_identifier}</p>}
    </div>
    {channel.can_manage && <div className="mt-4 space-y-3">
      <RoundedInput label="Method name" maxLength={100} value={name} onChange={e=>setName(e.target.value)}/>
      {!channel.is_primary && <label className="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" className="size-5 accent-brand" checked={primary} onChange={e=>setPrimary(e.target.checked)}/>Make primary for this business</label>}
      {failed && <p role="alert">Could not save payment method.</p>}
    </div>}
    {!transactions && <p role="status">Activity unavailable</p>}
    {transactions && <div className="mt-4 space-y-3 text-sm">
      <h3 className="font-semibold">Today’s activity</h3>
      {isDigital && <p>Pending {pendingCount} · Failed {failedCount}</p>}
      {transactions.slice(0,5).map(tx=><div key={tx.id} className="flex justify-between gap-2 border-t border-edge-soft py-3">
        <span className="min-w-0 break-words">{tx.internal_reference}<span className="block text-xs text-ink-soft">{new Date(tx.paid_at || tx.created_at).toLocaleTimeString('en-GB',{timeZone:zone})} · {tx.type}</span></span>
        <span className="text-right">{money(tx.gross_amount,tx.currency)}<span className="block text-xs capitalize">{tx.status}</span></span>
      </div>)}
    </div>}
  </WorkspaceSheet>
}
