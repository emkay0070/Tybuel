import test from 'node:test';
import assert from 'node:assert/strict';
import { totals, matching, csv, details, money } from './records.ts';

const sale={id:1,customer:{name:'Ari'},payment_method_id:4,status:'completed',type:'payment',
  currency:'USD',gross_amount:'12.34',net_amount:'11.14',gateway_fee:'0.80',platform_fee:'0.30',
  tax_amount:'0.10',paid_at:'2026-12-17T21:00:00Z',created_at:'2026-12-17T20:55:00Z'};
test('only completed paid receipts count, separate refunds, attempts, currencies and fees',()=>{
  const rows=[sale,{...sale,type:'refund',gross_amount:'-2.00'},{...sale,status:'pending'},
    {...sale,paid_at:null},{...sale,type:'adjustment'},{...sale,currency:'UGX',gross_amount:'500.00'}];
  const [usd,ugx]=totals(rows);
  assert.deepEqual(usd,{code:'USD',gross:'USD 12.34',refunds:'USD 2',count:1,average:'USD 12.34'});
  assert.equal(ugx.gross,'UGX 500');
  const row=details(sale,'Africa/Kampala');
  assert.equal(row.fees,'USD 1.20');
  assert.equal(row.net,'USD 11.14');
  assert.match(row.date,/18 Dec/);
});
test('missing values stay unknown and large decimals stay exact',()=>{
  assert.equal(totals([{...sale,gross_amount:null}])[0].gross,'—');
  assert.equal(details({...sale,tax_amount:null}).fees,'—');
  assert.equal(money('9007199254740993.01','USD'),'USD 9,007,199,254,740,993.01');
  assert.equal(totals([],['USD'])[0].average,'—');
});
test('export covers all matches beyond page one and escapes formulas, quotes and delimiters',()=>{
  const rows=Array.from({length:31},(_,id)=>({...sale,id,internal_reference:'Ref'+id,notes:'  =SUM(1,2)"'}));
  rows.push({...sale,payment_method_id:5},{...sale,status:'failed'},{...sale,customer:{name:'Other'}});
  assert.equal(matching(rows,'','','').length,34);
  const data=csv(matching(rows,'4','completed','ARI'));
  assert.equal(data.split('\r\n').length,32);
  assert.ok(data.includes('"Ref30"'));
  assert.ok(data.includes("\"'  =SUM(1,2)\"\"\""));
  assert.ok(data.includes(',12.34,0.80,0.30,0.10,11.14,'));
  assert.equal(matching(rows,'','','ref30').length,1);
  for(const name of ['+1','-2','@abc','\t=1','\r=1','\n=1']) assert.ok(csv([{...sale,customer:{name}}]).includes("\"'"+name+'"'));
});
