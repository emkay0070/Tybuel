import { test } from 'node:test';
import assert from 'node:assert/strict';
import { normalize, forDay, layout, temporalLabel, matches } from './schedule.ts';

const make = (time, duration, id = time) => normalize({
  id, time, date:'2026-12-17', status:'confirmed', operational_state:'upcoming',
  service:{name:'Trim', duration, price:9000}, booked_price:5000, specialist:{id:'A', name:'Alex'},
}, 'Africa/Kampala', new Date('2026-12-17T09:00:00Z'));

test('past due overrides a stale upcoming state without mutating lifecycle or price', () => {
  const b = make('10:00',15);
  assert.equal(temporalLabel(b),'Past due');
  assert.equal(b.status,'confirmed');
  assert.equal(b.price,5000);
  assert.equal(matches(b,'A','upcoming',''),false);
  assert.equal(matches(b,'A','needs-attention',''),true);
  assert.equal(matches(b,'B','all',''),false);
});
test('short, medium and long cards share lanes only when times allow',()=>{
  const rows = layout([make('10:00',15),make('10:05',30),make('10:15',90)]);
  assert.deepEqual(rows.map(({booking,lane,lanes})=>[booking.start,booking.duration,lane,lanes]),
    [[600,15,0,2],[605,30,1,2],[615,90,0,2]]);
});
test('late booking remains on its start date and crosses midnight',()=>{
  const b = make('23:29',45);
  assert.equal(temporalLabel(b),'Upcoming');
  assert.equal(b.endTime,'12:14 AM');
  assert.equal(b.start,1409);
  assert.equal(forDay([b],'2026-12-14').length,0);
  assert.equal(forDay([b],'2026-12-17').length,1);
});
