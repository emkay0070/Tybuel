export type Transaction = {
  id:string; paid_at?:string|null; currency?:string; payment_method_id?:string|number|null; created_at:string; internal_reference?:string; type:string; status:string;
  gross_amount:number|string; net_amount:number|string; gateway_fee:number|string;
  platform_fee:number|string; tax_amount:number|string; notes?:string;
  customer?:{name?:string;first_name?:string;last_name?:string}; booking?:{customer?:{name?:string}};
  paymentMethod?:{display_name:string}; payment_method?:{display_name:string};
};

export type Period={collections?:Record<string,{total_received:number;total_refunds:number;average_sale:number;transaction_count:number}>;rows:Transaction[]; zone:string; from:string; to:string};
type Amount=string|number|null|undefined;
const zero=BigInt(0), hundred=BigInt(100);

// Transaction columns are decimal(…,2). Keep arithmetic and CSV independent of floating point.
function cents(value:Amount) {
  const raw=String(value);
  if(!/^-?\d+(?:\.\d{1,2})?$/.test(raw)) return null;
  const [whole,fraction='']=raw.split('.');
  return BigInt(whole+fraction.padEnd(2,'0'));
}
function decimal(n:bigint) {
  const mag=n<zero?-n:n;
  return (n<zero?'-':'')+String(mag/hundred)+'.'+String(mag%hundred).padStart(2,'0');
}
function sum(values:Amount[],absolute=false) {
  let total=zero;
  for(const value of values){
    const n=cents(value);
    if(n===null) return null;
    total+=absolute && n<zero?-n:n;
  }
  return total;
}
export function money(value:Amount,currency?:string) {
  const n=cents(value);
  if(n===null || !currency || !/^[A-Z]{3}$/.test(currency)) return '—';
  const [whole,part]=decimal(n).split('.');
  return currency+' '+whole.replace(/\B(?=(\d{3})+(?!\d))/g,',')+(part==='00'?'':'.'+part);
}
export function totals(rows:Transaction[],defaults:string[]=[]){
  const groups=new Map<string,Transaction[]>();
  for(const row of rows){
    const code=row.currency || '';
    if(!groups.has(code)) groups.set(code,[]);
    groups.get(code)!.push(row);
  }
  if(!groups.size) for(const code of defaults) groups.set(code,[]);
  return Array.from(groups,([code,items])=>{
    const completed=items.filter(x=>x.status==='completed' && x.paid_at);
    const sales=completed.filter(x=>x.type==='payment');
    const gross=sum(sales.map(x=>x.gross_amount));
    const refunds=sum(completed.filter(x=>x.type==='refund').map(x=>x.gross_amount),true);
    const divisor=BigInt(sales.length);
    // Round once to the nearest minor unit.
    const average=gross===null || !sales.length ? null :
      ((gross+(gross<zero?-divisor:divisor)/BigInt(2))/divisor);
    const display=(n:bigint|null)=>money(n===null?null:decimal(n),code);
    return {code,gross:display(gross),refunds:display(refunds),count:sales.length,average:display(average)};
  });
}
export const methodKey=(x:Transaction)=>String(x.payment_method_id??'unassigned');
export const methodName=(x:Transaction)=>x.payment_method?.display_name || x.paymentMethod?.display_name || (x.payment_method_id ? 'Method '+x.payment_method_id : 'Unassigned');
export const customerName=(x:Transaction)=>x.customer?.name || [x.customer?.first_name,x.customer?.last_name].filter(Boolean).join(' ') || x.booking?.customer?.name || '—';
export function matching(rows:Transaction[],method:string,status:string,search:string){
  return rows.filter(x=>(!method || methodKey(x)===method) && (!status || status===x.status) &&
    [customerName(x),x.internal_reference].some(v=>v?.toLowerCase().includes(search.trim().toLowerCase())));
}
export function details(x:Transaction, timeZone?:string){
  const fees=sum([x.gateway_fee,x.platform_fee,x.tax_amount]);
  return {customer:customerName(x),method:methodName(x),
    date:new Date(x.paid_at || x.created_at).toLocaleDateString('en-GB',{timeZone,day:'numeric',month:'short',year:'numeric'}),
    fees:money(fees===null?null:decimal(fees),x.currency),gross:money(x.gross_amount,x.currency),net:money(x.net_amount,x.currency)};
}
function cell(value:unknown){
  const text=String(value??'');
  return '"'+(/^[\s\u0000-\u001f\ufeff]*[=+\-@]|^[\t\r\n]/.test(text)?"'":'')+text.replaceAll('"','""')+'"';
}
function numberCell(value:Amount){
  return cents(value)===null?'':String(value);
}
export function csv(rows:Transaction[]){
  return '\ufeff'+['ID,Reference,Paid at,Created at,Customer,Method,Type,Status,Currency,Gross,Gateway fee,Platform fee,Tax,Net,Notes',
    ...rows.map(x=>[...[x.id,x.internal_reference,x.paid_at,x.created_at,customerName(x),methodName(x),x.type,x.status,x.currency].map(cell),
      ...[x.gross_amount,x.gateway_fee,x.platform_fee,x.tax_amount,x.net_amount].map(numberCell),cell(x.notes)].join(','))].join('\r\n');
}
