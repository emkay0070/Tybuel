import {test} from 'node:test';
import assert from 'node:assert/strict';
import {appointmentGroups} from './activity.ts';

test('floor and booking status cannot double-count appointments',()=>{
  const groups=appointmentGroups([{status:'confirmed',operational_state:'checked_in'},
    {status:'confirmed',operational_state:'in_service'},{status:'completed',operational_state:'in_service'},
    {status:'pending_payment'},{status:'confirmed'},{status:'rescheduled'}]);
  assert.deepEqual(Object.values(groups),[1,1,1,1,1,1]);
  assert.equal(Object.values(appointmentGroups([])).reduce((a,b)=>a+b),0);
});
