type Appointment = {status:string; operational_state?:string|null};

// Assign once, with terminal states taking precedence over stale floor states.
export function appointmentGroups(rows:Appointment[]) {
  const counts = {Confirmed:0,'In progress':0,Waiting:0,Pending:0,Completed:0,Other:0};
  for(const {status,operational_state:state} of rows){
    if(status==='completed') counts.Completed++;
    else if(state==='in_service' || ['in_progress','in-progress'].includes(status)) counts['In progress']++;
    else if(['arrived','waiting','checked_in'].includes(state || '')) counts.Waiting++;
    else if(status==='confirmed') counts.Confirmed++;
    else if(['pending','pending_approval','pending_payment','awaiting_approval'].includes(status)) counts.Pending++;
    else counts.Other++;
  }
  return counts;
}
