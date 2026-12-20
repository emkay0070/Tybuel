'use client';

import { useRef, useState } from 'react';
import { WorkspaceSheet, RoundedInput } from '@/components/ui/WorkspaceSheets';
import { Button } from '@/components/ui/button';
import { appearance, type Method } from './channels';
import { formatCurrency, DEFAULT_CURRENCY } from '@/lib/currency';
import { X, Plus } from 'lucide-react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useRole } from '@/contexts/RoleContext';
import { apiClient } from '@/lib/api-client';

type SalePerson = { id: string; name: string; phone?: string; role?: string };
type SaleProduct = Pick<SaleItem, 'id' | 'name' | 'price'>;
type Step = 'customer' | 'items' | 'specialist' | 'payment' | 'success';

interface WalkInSaleProps {
  isOpen: boolean;
  onClose: () => void;
  providerId: string;
  register?:string;
  methods:Method[];
}

interface SaleItem {
  id: string;
  type: 'service' | 'product';
  name: string;
  price: number;
  quantity: number;
}

export default function WalkInSale({ isOpen, onClose, providerId, methods, register }: WalkInSaleProps) {
  const { locationId, organizationId } = useRole();
  const [step, setStep] = useState<Step>('customer');
  const [customerSearch, setCustomerSearch] = useState('');
  const [selectedCustomer, setSelectedCustomer] = useState<SalePerson | null>(null);
  const [items, setItems] = useState<SaleItem[]>([]);
  const [selectedSpecialist, setSelectedSpecialist] = useState<SalePerson | null>(null);
  const options=methods.filter(m=>['cash','mtn','airtel','visa'].includes(m.provider));
  const initial=register || String(options.find(m=>m.provider==='cash')?.id ?? '');
  const [paymentMethod, setPaymentMethod] = useState(initial);
  const saleKey = useRef<string | null>(null);
  const [isProcessing, setIsProcessing] = useState(false);
  const queryClient = useQueryClient();

  // Fetch customers for search
  const { data: customers = [], isLoading: isSearchingCustomers } = useQuery({
    queryKey: ['customers-search', organizationId, providerId, locationId, customerSearch],
    queryFn: () => apiClient.getCustomers({ search: customerSearch, provider_id: providerId, location_id: locationId }),
    enabled: step === 'customer' && customerSearch.length >= 2,
  });

  // Fetch services
  const { data: services = [] } = useQuery({
    queryKey: ['services', providerId, locationId],
    queryFn: () => apiClient.getServices({ provider_id: providerId, location_id: locationId }),
    enabled: isOpen,
  });

  // Fetch staff/specialists
  const { data: staff = [] } = useQuery({
    queryKey: ['staff', providerId, locationId],
    queryFn: () => apiClient.getStaff({ provider_id: providerId, location_id: locationId }),
    enabled: isOpen,
  });

  // Create transaction mutation
  const createTransaction = useMutation({
    mutationFn: (data: Record<string, unknown>) => apiClient.recordManualTransaction(data,{providerId,locationId}),
    onSuccess: () => {
      saleKey.current = null;
      queryClient.invalidateQueries({ queryKey: ['transactions'] });
      queryClient.invalidateQueries({ queryKey: ['transaction-summary'] });
      queryClient.invalidateQueries({ queryKey: ['operational-dashboard'] });
      setStep('success');
      setIsProcessing(false);
    },
    onError: () => {
      setIsProcessing(false);
      alert('Failed to complete sale. Please try again.');
    },
  });

  const totalAmount = items.reduce((sum, item) => sum + (item.price * item.quantity), 0);

  const handleSelectCustomer = (customer: SalePerson) => {
    setSelectedCustomer(customer);
    setStep('items');
  };

  const handleAddItem = (item: SaleProduct, type: 'service' | 'product') => {
    const existingIndex = items.findIndex(i => i.id === item.id);
    if (existingIndex >= 0) {
      const updated = [...items];
      updated[existingIndex].quantity += 1;
      setItems(updated);
    } else {
      setItems([...items, {
        id: item.id,
        type,
        name: item.name,
        price: item.price,
        quantity: 1,
      }]);
    }
  };

  const handleRemoveItem = (index: number) => {
    const updated = [...items];
    updated.splice(index, 1);
    setItems(updated);
  };

  const handleCompleteSale = () => {
    if (items.length === 0) {
      alert('Please add at least one item.');
      return;
    }

    const selected=options.find(m=>String(m.id)===paymentMethod);
    if(!selected || (selected.currency && selected.currency!==DEFAULT_CURRENCY)){
      alert('Select a method in the service currency ('+DEFAULT_CURRENCY+').');
      return;
    }
    setIsProcessing(true);

    const payload = {
      idempotency_key: saleKey.current ??= crypto.randomUUID(),
      sale_event: 'walk_in_sale',
      booking_id: null,
      customer_id: selectedCustomer?.id || null,
      type: 'payment',
      amount: totalAmount,
      payment_method_id: paymentMethod,
      currency: selected.currency || DEFAULT_CURRENCY,
      notes: `Walk-in sale: ${items.map(i => `${i.quantity}x ${i.name}`).join(', ')}`,
      provider_reference: selectedSpecialist?.id ? `staff:${selectedSpecialist.id}` : null,
    };

    createTransaction.mutate(payload);
  };

  const handleReset = () => {
    setStep('customer');
    setCustomerSearch('');
    setSelectedCustomer(null);
    setItems([]);
    setSelectedSpecialist(null);
    setPaymentMethod(initial);
  };

  const handleClose = () => {
    if (isProcessing) return;
    handleReset();
    onClose();
  };


  if (!isOpen) return null;
  const back = {items:'customer',specialist:'items',payment:'specialist'} as const;
  const group='space-y-3 rounded-3xl bg-panel p-4';
  const row='flex w-full min-h-12 items-center justify-between gap-3 rounded-2xl px-3 py-2 text-left text-sm hover:bg-panel-2';
  return <WorkspaceSheet full title="Walk-in sale" close={handleClose} footer={<div className="flex gap-2">
    {step!=='customer' && step!=='success' && <Button variant="ghost" disabled={isProcessing} onClick={()=>setStep(back[step])}>Back</Button>}
    {step==='customer' && <Button className="flex-1" onClick={()=>{setSelectedCustomer(null);setStep('items')}}>Continue anonymously</Button>}
    {step==='items' && <Button className="flex-1" disabled={!items.length} onClick={()=>setStep('specialist')}>Continue</Button>}
    {step==='specialist' && <Button className="flex-1" onClick={()=>setStep('payment')}>Continue</Button>}
    {step==='payment' && <Button className="flex-1" disabled={isProcessing || !options.some(m=>String(m.id)===paymentMethod)} onClick={handleCompleteSale}>{isProcessing?'Processing…':'Complete sale'}</Button>}
    {step==='success' && <><Button variant="ghost" onClick={handleReset}>New walk-in</Button><Button className="flex-1" onClick={handleClose}>Done</Button></>}
  </div>}>
    <div key={step} className="space-y-4">
      {step==='customer' && <section className={group}>
        <RoundedInput label="Customer" type="search" placeholder="Search by name or phone" value={customerSearch} onChange={e=>setCustomerSearch(e.target.value)}/>
        {isSearchingCustomers ? <p role="status">Searching…</p> : customerSearch.length>=2 && !customers.length && <p>No matching customers</p>}
        {customers.map((person:SalePerson)=><button key={person.id} className={row} onClick={()=>handleSelectCustomer(person)}>{person.name}<span className="text-ink-soft">{person.phone}</span></button>)}
      </section>}
      {step==='items' && <>
        {items.length>0 && <section className={group}>
          <h3 className="font-semibold">Selected items</h3>
          {items.map((item,i)=><div className="flex items-center gap-2 text-sm" key={item.id}>
            <span className="flex-1">{item.quantity} × {item.name}</span>{formatCurrency(item.price*item.quantity)}
            <button className="grid size-11 place-items-center" aria-label={'Remove '+item.name} onClick={()=>handleRemoveItem(i)}><X size={17}/></button>
          </div>)}
          <strong className="block border-t border-edge-soft pt-3">Total · {formatCurrency(totalAmount)}</strong>
        </section>}
        <section className={group}><h3 className="font-semibold">Services</h3>
          {services.map((service:SaleProduct)=><button key={service.id} className={row} onClick={()=>handleAddItem(service,'service')}>
            <span className="flex-1">{service.name}</span>{formatCurrency(service.price)}<Plus size={16}/>
          </button>)}
        </section>
      </>}
      {step==='specialist' && <section className={group}>
        <h3 className="font-semibold">Specialist</h3>
        <button className={row+(!selectedSpecialist?' bg-brand/10':'')} aria-pressed={!selectedSpecialist} onClick={()=>setSelectedSpecialist(null)}>Unassigned</button>
        {staff.map((person:SalePerson)=><button key={person.id} aria-pressed={person.id===selectedSpecialist?.id} className={row+(person.id===selectedSpecialist?.id?' bg-brand/10':'')} onClick={()=>setSelectedSpecialist(person)}>{person.name}<span>{person.role}</span></button>)}
      </section>}
      {(step==='payment'||step==='success') && <div className={group}>
        <h3 className="text-sm text-ink-soft">{step==='success'?'Sale complete':'Amount due'}</h3>
        <strong className="block text-2xl">{formatCurrency(totalAmount)}</strong>
        <p>{selectedCustomer?.name}</p><p>{selectedSpecialist?.name}</p>
      </div>}
      {step==='payment' && <fieldset className={group}>
        <legend className="sr-only">Payment method</legend>
        <h3 className="font-semibold">Payment method</h3>
        {!options.length && <p>No configured method supports walk-in sales.</p>}
        {options.map(method=>{
          const {Icon}=appearance(method.provider);
          return <label className={row} key={method.id}><Icon size={18}/><span className="flex-1">{method.display_name}</span>
            <input type="radio" className="size-5 accent-brand" name="method" checked={paymentMethod===String(method.id)} onChange={()=>setPaymentMethod(String(method.id))}/>
          </label>
        })}
      </fieldset>}
    </div>
  </WorkspaceSheet>
}
