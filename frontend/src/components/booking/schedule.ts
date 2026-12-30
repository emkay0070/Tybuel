export type Mode = 'agenda' | 'day' | 'work-week' | 'week' | 'month';
export type Person = { id: string; name: string; specialist_id?: string };
export type ClientIdentity = { id?: string; name?: string; phone?: string; identity?: 'guest' | 'registered' };
export interface RawBooking {
  service_sessions?: {id:string; name:string; status:string; start?:string; end?:string}[];
  sessions?: {id:string; status:string; started_at?:string|null; actual_end_at?:string|null}[];
  balance?: {status:string;payment:string;paid:number|null;due:number|null;remaining:number|null;currency:string};
  booked_price?: number | null; booked_currency?: string | null;
  id: string; date: string; time: string; end_time?: string; status: string;
  scheduled?: { date?: string; start_time?: string; end_time?: string; timezone?: string };
  starts_at?: string; location?: { name?: string; timezone?: string };
  customer?: ClientIdentity; service?: { id?: string; name?: string; duration?: number; price?: number };
  specialist?: Person; staff?: Person; specialist_id?: string; staff_id?: string;
  operational_state?: string; grace_period_started_at?: string; grace_period_ends_at?: string;
  notes?: string; resolution?: { outcome: string; reason_code: string; notes?: string; follow_up_required: boolean; follow_up_status?: string } | null;
}

const pad = (n: number) => String(n).padStart(2, '0');
export function clock(date: Date, timeZone: string) {
  const parts = new Intl.DateTimeFormat('en-GB', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date);
  const get = (key: string) => parts.find(p => p.type === key)!.value;
  return { date: get('year') + '-' + get('month') + '-' + get('day'), minute: Number(get('hour')) * 60 + Number(get('minute')) };
}
// Calendar keys represent civil days, never instants in the browser's timezone.
export const civil = (key: string) => new Date(key + 'T12:00:00');
export const keyOf = (d: Date) => [d.getFullYear(), pad(d.getMonth()+1), pad(d.getDate())].join('-');
export function shift(key: string, days: number) {
  const d = civil(key);
  d.setDate(d.getDate() + days);
  return keyOf(d);
}
export function advance(key: string, mode: Mode, step: number) {
  if (mode !== 'month') return shift(key, step * (mode === 'week' ? 7 : mode === 'work-week' ? 5 : 1));
  const d = civil(key);
  const day = d.getDate();
  d.setMonth(d.getMonth() + step, 1);
  d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth()+1, 0).getDate()));
  return keyOf(d);
}
export function dates(key: string, mode: Mode) {
  const first = mode === 'month' ? key.slice(0,8) + '01' : key;
  const start = mode === 'week' || mode === 'month' ? shift(first, -civil(first).getDay()) : first;
  const last = civil(first);
  last.setMonth(last.getMonth()+1, 0);
  const count = mode === 'month' ? Math.ceil((last.getDate()+civil(first).getDay())/7)*7 : mode === 'week' ? 7 : mode === 'work-week' ? 5 : 1;
  return Array.from({length: count}, (_,i) => shift(start,i));
}
export function minuteOf(value?: string) {
  const match = value?.trim().match(/^(\d{1,2}):(\d{2})(?::\d{2})?\s*(AM|PM)?$/i);
  if (!match || +match[2] > 59 || +match[1] > (match[3] ? 12 : 23)) return null;
  const hour = match[3] ? +match[1]%12 + (match[3].toUpperCase() === 'PM' ? 12 : 0) : +match[1];
  return hour*60 + +match[2];
}
export const hhmm = (m: number) => pad(Math.floor(m/60)%24) + ':' + pad(m%60);
export const label = (m: number) => (Math.floor(m/60)%12 || 12) + ':' + pad(m%60) + (m%1440 >= 720 ? ' PM' : ' AM');
export function normalize(b: RawBooking, zone: string, now: Date) {
  const key = (b.scheduled?.date || b.date || '').slice(0,10);
  const start = minuteOf(b.scheduled?.start_time || b.time);
  if (start === null || !/^\d{4}-\d{2}-\d{2}$/.test(key)) return null;
  const end = minuteOf(b.scheduled?.end_time || b.end_time);
  const duration = (end === null ? 0 : (end-start+1440)%1440) || Number(b.service?.duration) || 0;
  const timezone = b.scheduled?.timezone || b.location?.timezone || zone;
  const local = clock(now, timezone);
  const instant = Date.parse(b.starts_at || '');
  const past = Number.isFinite(instant) ? instant < now.getTime() : key < local.date || (key === local.date && start < local.minute);
  const active = [b.status,b.operational_state].some(v => ['arrived','waiting','checked_in','in_service','in_progress','in-progress'].includes(v || ''));
  const closed = ['cancelled','canceled','completed','no_show','rejected','expired','resolved'].includes(b.status) || !!b.resolution?.outcome;
  const attention = !closed && !active && (b.operational_state === 'needs_resolution' || (past && b.operational_state !== 'grace_period'));
  const upcoming = !closed && !active && !past && !attention;
  const staffName = b.specialist?.name || b.staff?.name || 'Unassigned';
  const staffId = b.specialist?.id || b.specialist_id || b.staff?.id || b.staff_id || (staffName === 'Unassigned' ? 'unassigned' : 'name:'+staffName);
  return { ...b, originalDate: key, date: civil(key).toLocaleDateString('en-US', {month:'short',day:'numeric',year:'numeric'}),
    staffId, staffName, timezone, start, duration, active, attention, upcoming, instant,
    time: label(start), endTime: duration ? label(start+duration) : '', customerName: b.customer?.name || 'Walk-in',
    serviceId: b.service?.id, service: b.service?.name || 'Service', phone: b.customer?.phone || '', price: b.booked_price ?? null };
}
export type Appointment = NonNullable<ReturnType<typeof normalize>>;
export function temporalLabel(b: {attention?: boolean; upcoming?: boolean; operational_state?: string}) {
  if (b.attention || b.operational_state === 'needs_resolution') return 'Past due';
  if (b.operational_state === 'grace_period') return 'Grace period';
  if (b.upcoming) return 'Upcoming';
  return '';
}
export function matches(b: Appointment, staff: string, status: string, search: string) {
  return (staff === 'everyone' || b.staffId === staff) &&
    (status === 'all' || (status === 'active' ? b.active : status === 'upcoming' ? b.upcoming : b.attention)) &&
    [b.customerName,b.service,b.staffName,b.phone].some(v => v.toLowerCase().includes(search.trim().toLowerCase()));
}
export function forDay(rows: Appointment[], key: string) {
  return rows.filter(b => b.originalDate === key).sort((a,b) => a.start-b.start);
}
// Reuse a lane only after its previous appointment ends.
export function layout(rows: Appointment[]) {
  const ends: number[] = [];
  const result: { booking: Appointment; lane: number; lanes: number }[] = [];
  let group = 0;
  for (const booking of [...rows].sort((a,b) => a.start-b.start)) {
    if (ends.every(end => end <= booking.start)) { ends.length = 0; group = result.length; }
    const free = ends.findIndex(end => end <= booking.start);
    const lane = free < 0 ? ends.length : free;
    ends[lane] = booking.start + (booking.duration || 15);
    result.push({booking,lane,lanes:ends.length});
    if (free < 0) for (let i=group; i<result.length; i++) result[i].lanes = ends.length;
  }
  return result;
}
