import axios, {type AxiosRequestConfig} from 'axios';
import { apiClient } from '@/lib/api-client';
import { portalApiClient } from '@/lib/portal-api-client';

export type Actor='business'|'specialist'|'customer'|'platform';
export type Target='service'|'staff'|'testimonial'|'logo'|'cover'|'gallery'|'background'|'portrait'|'portfolio'|'craft'|'timeline';
export type Destination={target:Target;entity?:string;slot?:string};
export type Asset={id:string;url:string|null;alt_text:string|null;visibility:string;purpose:string;managed:boolean;created_at:string;mime_type:string;size:number;width:number;height:number};
export type Grant={name:string;permission:string;recipient_kind:string;recipient_id:string};
export type Detail=Asset & {owner_kind:string;uploaded_by_you:boolean;in_use:boolean;can_share:boolean;can_publish:boolean;can_delete:boolean;grants:Grant[];usages:(Destination & {label:string;title:string})[]};
export type Choice={id:string;name:string;slug?:string;handle?:string};
export type Page={data:Asset[];current_page:number;last_page:number;total:number};
export const button='inline-flex min-h-10 items-center justify-center gap-2 rounded-full border border-edge bg-panel px-4 text-sm font-medium text-ink hover:bg-panel-2 disabled:opacity-50';
export const primary='inline-flex min-h-11 items-center justify-center gap-2 rounded-full bg-brand px-5 text-sm font-semibold text-on-brand disabled:opacity-50';
export const field='min-h-11 min-w-0 rounded-2xl border border-edge bg-panel px-3 text-sm text-ink';
export const title=(item:Asset)=>item.alt_text||item.purpose.replaceAll('_',' ')+' photo';
export function request<T>(actor:Actor,path:string,config:AxiosRequestConfig={}) {
  return actor==='customer'?portalApiClient.mediaRequest<T>(path,config):apiClient.mediaRequest<T>(actor,path,config);
}
export function message(err:unknown){
  if(axios.isCancel(err)) return 'Transfer cancelled. Refresh to check any completed upload.';
  if(!axios.isAxiosError(err))return err instanceof Error?err.message:'Could not complete this action.';
  const data=err.response?.data;
  if(data?.code==='media_in_use')return 'Still in use. Remove remaining placements before deleting.';
  if(err.response?.status===409)return 'The placement changed or already exists. Refresh before trying again.';
  if([403,404].includes(err.response?.status??0))return 'This item is unavailable or your access has changed.';
  if(err.response?.status===422)return String(Object.values(data.errors||{}).flat()[0]||'Check the image and destination.');
  return 'Unable to complete the request. Please try again.';
}
export async function place(actor:Actor,d:Destination,ids:string[],unlink=false){
  const {target,entity,slot}=d;
  const id=ids[0];
  if(target==='gallery'){
    return request(actor,unlink?'/gallery/'+id:'/gallery',{method:unlink?'DELETE':'POST',data:unlink?undefined:{media_id:id}});
  }
  if(target==='portrait'||target==='portfolio'){
    return request(actor,'/specialist-portal/media/'+target,{method:'PUT',data:{ids,unlink}});
  }
  if(!entity) throw new Error('Select a destination first.');
  if(target==='timeline'){
    return request(actor,'/portal/timeline/'+entity+'/photos',{method:'POST',data:{type:slot?.startsWith('before')?'before':'after',...(unlink?{unlink:true,expected:id}:{media_id:id})}});
  }
  if(target==='craft'){
    return request(actor,'/specialist-portal/craft/services/'+entity,{method:'PUT',data:{image_media_id:unlink?null:id}});
  }
  return request(actor,'/media/placements/'+target+'/'+entity,{method:'PUT',data:unlink?{media_id:null,expected:id}:{media_id:id}});
}
