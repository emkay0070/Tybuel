'use client';

import { useState, useCallback, useMemo } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { motion, AnimatePresence } from 'framer-motion';
import {
  CreditCard, Smartphone, Plus, ArrowUpRight, ArrowDownRight,
  Settings, Clock, User, Banknote, Wifi, ChevronLeft, ChevronRight,
  Wallet
} from 'lucide-react';
import DashboardLayout from '@/components/DashboardLayout';
import RequestPaymentModal from '@/components/payments/RequestPaymentModal';
import AddMethodWizard from '@/components/payments/AddMethodWizard';
import LedgerTable from '@/components/payments/LedgerTable';
import { apiClient } from '@/lib/api-client';
import { useRole } from '@/contexts/RoleContext';

// ─── Config Mapping ───────────────────────────────────────────────────────────
// We map the backend "provider" string to frontend visual configurations
const CHANNEL_CONFIG: Record<string, { Icon: React.ElementType; gradient: string; border: string }> = {
  flutterwave: {
    Icon: Wifi,
    gradient: 'linear-gradient(135deg, #4C3EBF, #6C5CE7, #A29BFE, #6C5CE7)',
    border: 'border-[#6C5CE7]/40',
  },
  mtn: {
    Icon: Smartphone,
    gradient: 'linear-gradient(135deg, #8B6914, #C9A227, #FFD700, #C9A227)',
    border: 'border-gold/40',
  },
  airtel: {
    Icon: Smartphone,
    gradient: 'linear-gradient(135deg, #8B1A10, #C0392B, #FF6B6B, #C0392B)',
    border: 'border-red-500/40',
  },
  visa: {
    Icon: CreditCard,
    gradient: 'linear-gradient(135deg, #0D1B6E, #1a237e, #3949AB, #1a237e)',
    border: 'border-blue-500/40',
  },
  cash: {
    Icon: Banknote,
    gradient: 'linear-gradient(135deg, #0A3D15, #1B5E20, #43A047, #1B5E20)',
    border: 'border-emerald-500/40',
  },
};

const formatCurrency = (amount: number) =>
  new Intl.NumberFormat('en-UG', { style: 'currency', currency: 'UGX', minimumFractionDigits: 0 }).format(Math.abs(amount));

const gradientStyle = `
  @keyframes gradientShift {
    0%   { background-position: 0% 50%; }
    50%  { background-position: 100% 50%; }
    100% { background-position: 0% 50%; }
  }
  .card-gradient-animated {
    background-size: 200% 200%;
    animation: gradientShift 6s ease infinite;
  }
`;

// ─── Component ────────────────────────────────────────────────────────────────
export default function PaymentsPage() {
  const { providerId } = useRole();
  const queryClient = useQueryClient();

  // State
  const [activeIndex, setActiveIndex] = useState(0);
  const [isRequestModalOpen, setIsRequestModalOpen] = useState(false);
  const [isHovered, setIsHovered] = useState(false);
  const [isWizardOpen, setIsWizardOpen] = useState(false);
  const [isSettingsModalOpen, setIsSettingsModalOpen] = useState(false);
  const [isAddModalOpen, setIsAddModalOpen] = useState(false);
  const [isDepositModalOpen, setIsDepositModalOpen] = useState(false);
  const [settingsFormData, setSettingsFormData] = useState({
    merchant_id: '',
    api_key: '',
    api_secret: '',
    api_subscription_key: '',
    environment: 'sandbox',
  });
  const [addFormData, setAddFormData] = useState({
    provider: 'mtn_momo',
    type: 'mobile_money',
    display_name: 'MTN MoMo',
    merchant_id: '',
    api_key: '',
    api_secret: '',
    api_subscription_key: '',
    environment: 'sandbox',
  });
  const [depositFormData, setDepositFormData] = useState({
    booking_deposit_enabled: false,
    deposit_type: 'percentage',
    deposit_value: 30,
    deposit_required_for: 'all',
    deposit_min_service_amount: 0,
  });
  const [verifying, setVerifying] = useState(false);
  const [verificationSuccess, setVerificationSuccess] = useState(false);
  const [addVerifying, setAddVerifying] = useState(false);
  const [addVerificationSuccess, setAddVerificationSuccess] = useState(false);

  // Queries
  const { data: paymentMethods = [], isLoading: isMethodsLoading } = useQuery({
    queryKey: ['payment-methods', providerId],
    queryFn: () => apiClient.getPaymentMethods({ provider_id: providerId }),
  });

  // Calculate active method
  const activeMethod = useMemo(() => {
    if (paymentMethods.length === 0) return null;
    // ensure activeIndex is in bounds
    return paymentMethods[activeIndex % paymentMethods.length];
  }, [paymentMethods, activeIndex]);

  // Fetch transactions only if we have an active method
  const { data: transactions = [], isLoading: isTxLoading } = useQuery({
    queryKey: ['transactions', providerId, activeMethod?.id],
    queryFn: () => apiClient.getTransactions({ 
      provider_id: providerId, 
      payment_method_id: activeMethod?.id,
      today: true // Future proof filtering
    }),
    enabled: !!activeMethod,
  });

  // Fetch today's summary
  const { data: summary } = useQuery({
    queryKey: ['transaction-summary', providerId],
    queryFn: () => apiClient.getTransactionSummary({ provider_id: providerId }),
  });

  // Fetch settlements
  const { data: settlements = [] } = useQuery({
    queryKey: ['settlements', providerId],
    queryFn: () => apiClient.getSettlements({ provider_id: providerId }),
  });

  // Load the canonical payment policy used by the booking engine
  const { data: bookingConfigData } = useQuery({
    queryKey: ['booking-config', providerId],
    queryFn: () => apiClient.getBookingConfig(providerId!),
    enabled: !!providerId,
  });

  // Stack Navigation
  const scrollPrev = useCallback(() => {
    if (paymentMethods.length > 0) {
      setActiveIndex(i => (i - 1 + paymentMethods.length) % paymentMethods.length);
    }
  }, [paymentMethods.length]);
  
  const scrollNext = useCallback(() => {
    if (paymentMethods.length > 0) {
      setActiveIndex(i => (i + 1) % paymentMethods.length);
    }
  }, [paymentMethods.length]);

  const handleWheel = useCallback((e: React.WheelEvent) => {
    if (e.deltaY > 0) scrollNext();
    else scrollPrev();
  }, [scrollNext, scrollPrev]);

  const handleSettingsClick = () => {
    if (!activeMethod) return;
    setSettingsFormData({
      merchant_id: activeMethod.merchant_id || '',
      api_key: '',
      api_secret: '',
      api_subscription_key: '',
      environment: activeMethod.environment || 'sandbox',
    });
    setVerificationSuccess(false);
    setIsSettingsModalOpen(true);
  };

  const handleVerifyCredentials = async () => {
    if (!activeMethod) return;
    setVerifying(true);
    setVerificationSuccess(false);
    try {
      const response = await apiClient.post(`/payment-methods/${activeMethod.id}/verify-credentials`, settingsFormData);
      if (response.data?.message) {
        setVerificationSuccess(true);
      }
    } catch (error: any) {
      const errorMessage = error?.response?.data?.message || error?.message || 'Unknown error occurred';
      alert('Verification failed: ' + errorMessage);
      setVerificationSuccess(false);
    } finally {
      setVerifying(false);
    }
  };

  const handleSaveSettings = async () => {
    if (!activeMethod) return;
    try {
      // Only send non-empty credential fields to avoid encryption errors
      const saveData: any = {
        merchant_id: settingsFormData.merchant_id || undefined,
        environment: settingsFormData.environment,
      };

      if (settingsFormData.api_key) saveData.api_key = settingsFormData.api_key;
      if (settingsFormData.api_secret) saveData.api_secret = settingsFormData.api_secret;
      if (settingsFormData.api_subscription_key) saveData.api_subscription_key = settingsFormData.api_subscription_key;

      await apiClient.put(`/payment-methods/${activeMethod.id}`, saveData);
      alert('Settings saved successfully!');
      setIsSettingsModalOpen(false);
      setVerificationSuccess(false);
    } catch (error: any) {
      const errorMessage = error?.response?.data?.message || error?.message || 'Unknown error occurred';
      alert('Failed to save settings: ' + errorMessage);
    }
  };

  const handleAddPaymentMethod = () => {
    setAddFormData({
      provider: 'mtn_momo',
      type: 'mobile_money',
      display_name: 'MTN MoMo',
      merchant_id: '',
      api_key: '',
      api_secret: '',
      api_subscription_key: '',
      environment: 'sandbox',
    });
    setAddVerificationSuccess(false);
    setIsAddModalOpen(true);
  };

  const handleVerifyAddCredentials = async () => {
    setAddVerifying(true);
    setAddVerificationSuccess(false);
    try {
      const response = await apiClient.post(`/payment-methods`, addFormData);
      if (response.data) {
        setAddVerificationSuccess(true);
        // Close modal after successful creation
        setTimeout(() => {
          setIsAddModalOpen(false);
          setAddVerificationSuccess(false);
        }, 1500);
      }
    } catch (error: any) {
      const errorMessage = error?.response?.data?.message || error?.message || 'Unknown error occurred';
      alert('Verification failed: ' + errorMessage);
      setAddVerificationSuccess(false);
    } finally {
      setAddVerifying(false);
    }
  };

  const handleOpenDepositModal = () => {
    const policy = bookingConfigData?.configuration?.payment_policy;
    const deposit = policy?.deposit ?? {};

    setDepositFormData({
      booking_deposit_enabled: policy?.strategy === 'deposit',
      deposit_type: deposit.type === 'fixed' ? 'fixed' : 'percentage',
      deposit_value: Number(deposit.amount ?? 20),
      deposit_required_for: deposit.required_for === 'above' ? 'above' : 'all',
      deposit_min_service_amount: Number(deposit.min_service_amount ?? 0),
    });
    setIsDepositModalOpen(true);
  };

  const handleSaveDepositSettings = async () => {
    if (!providerId) {
      alert('Provider context is not ready. Please refresh and try again.');
      return;
    }

    const enabled = depositFormData.booking_deposit_enabled;

    if (enabled) {
      if (depositFormData.deposit_type === 'percentage' && (depositFormData.deposit_value <= 0 || depositFormData.deposit_value > 100)) {
        alert('Deposit percentage must be greater than 0 and at most 100.');
        return;
      }
      if (depositFormData.deposit_type === 'fixed' && depositFormData.deposit_value <= 0) {
        alert('Deposit amount must be greater than 0.');
        return;
      }
      if (depositFormData.deposit_required_for === 'above' && depositFormData.deposit_min_service_amount <= 0) {
        alert('Enter the minimum service amount that requires a deposit.');
        return;
      }
    }

    const existingPolicy: Record<string, unknown> =
      bookingConfigData?.configuration?.payment_policy ?? {};
    const existingDeposit =
      typeof existingPolicy.deposit === 'object' && existingPolicy.deposit !== null
        ? (existingPolicy.deposit as Record<string, unknown>)
        : {};
    let strategy = typeof existingPolicy.strategy === 'string' ? existingPolicy.strategy : 'no_payment';
    if (enabled) {
      strategy = 'deposit';
    } else if (strategy === 'deposit') {
      strategy = 'no_payment';
    }

    const paymentPolicy = {
      ...existingPolicy,
      strategy,
      deposit: {
        refundable: true,
        refund_deadline_hours: 24,
        transferable: false,
        ...existingDeposit,
        type: depositFormData.deposit_type,
        amount: depositFormData.deposit_value,
        required_for: depositFormData.deposit_required_for,
        min_service_amount: depositFormData.deposit_min_service_amount,
      },
    };

    try {
      await apiClient.updateBookingConfig(providerId, { payment_policy: paymentPolicy });
      await queryClient.invalidateQueries({ queryKey: ['booking-config', providerId] });
      alert('Deposit settings saved successfully!');
      setIsDepositModalOpen(false);
    } catch (error: any) {
      const errorMessage = error?.response?.data?.message || error?.message || 'Unknown error occurred';
      alert('Failed to save deposit settings: ' + errorMessage);
    }
  };

  // Loading State
  if (isMethodsLoading) {
    return (
      <DashboardLayout>
        <div className="max-w-[1400px] mx-auto pb-20 overflow-x-hidden flex items-center justify-center min-h-[60vh]">
          <div className="animate-pulse w-10 h-10 rounded-full bg-[#6C5CE7]/20 border border-[#6C5CE7]/30" />
        </div>
      </DashboardLayout>
    );
  }

  // ─── Empty State ────────────────────────────────────────────────────────────
  if (paymentMethods.length === 0) {
    return (
      <DashboardLayout>
        <div className="max-w-[1400px] mx-auto pb-20 overflow-x-hidden">
          <div className="flex flex-col md:flex-row items-start md:items-center justify-between mb-8 gap-6">
            <div>
              <h1 className="text-3xl font-bold text-text-primary tracking-tight">Financials & Ledger</h1>
              <p className="text-text-secondary text-sm mt-1">Configure your payment channels.</p>
            </div>
          </div>

          <div className="flex flex-col items-center justify-center min-h-[50vh] text-center max-w-md mx-auto">
            <div className="w-24 h-24 mb-6 rounded-3xl bg-card border border-border-light flex items-center justify-center shadow-2xl relative">
               <Wallet className="w-10 h-10 text-text-primary/50" />
               <div className="absolute inset-0 rounded-3xl bg-gradient-to-tr from-transparent via-white/5 to-transparent pointer-events-none" />
            </div>
            <h2 className="text-2xl font-bold text-text-primary tracking-tight mb-3">Your wallet is empty</h2>
            <p className="text-text-secondary leading-relaxed mb-8">
              Add your first payment channel to start accepting customer payments and tracking revenue.
            </p>
            <button 
              onClick={() => setIsWizardOpen(true)}
              className="flex items-center gap-2 px-6 py-3.5 bg-white text-black hover:bg-gray-100 rounded-2xl font-semibold transition-colors shadow-lg"
            >
              <Plus className="w-5 h-5" />
              Add Payment Method
            </button>
          </div>
        </div>

        <AddMethodWizard 
          isOpen={isWizardOpen} 
          onClose={() => setIsWizardOpen(false)} 
          providerId={providerId || ''} 
        />
      </DashboardLayout>
    );
  }

  // ─── Main View ──────────────────────────────────────────────────────────────
  const activeConfig = activeMethod ? (CHANNEL_CONFIG[activeMethod.provider] || CHANNEL_CONFIG['cash']) : null;
  const ActiveIcon = activeConfig?.Icon || Banknote;

  // Derive stats for the active card based on fetched transactions
  const activeTodayCollected = transactions
    .filter((tx: any) => tx.status === 'completed' || tx.status === 'paid')
    .reduce((sum: number, tx: any) => sum + Number(tx.gross_amount), 0);
  const activeTodayCount = transactions.length;

  return (
    <DashboardLayout>
      <style>{gradientStyle}</style>

      <div className="max-w-[1400px] mx-auto pb-20 overflow-x-hidden">
        <div className="flex flex-col md:flex-row items-start md:items-center justify-between mb-8 gap-6">
          <div>
            <h1 className="text-3xl font-bold text-text-primary tracking-tight">Financials & Ledger</h1>
            <p className="text-text-secondary text-sm mt-1">Monitor channels, track net profits, and manage settlements.</p>
          </div>
          <div className="flex items-center gap-2 sm:gap-3 w-full sm:w-auto">
            <button 
              onClick={() => setIsWizardOpen(true)}
              className="flex items-center gap-2 px-3 sm:px-5 py-2.5 bg-card border border-border-light rounded-xl text-text-primary hover:bg-white/10 transition-colors font-medium text-sm"
            >
              <Plus className="w-4 h-4" />
              <span className="hidden sm:inline">Add Method</span>
              <span className="sm:hidden">Add</span>
            </button>
          </div>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 mb-8">
          
          {/* ── Top section: Wallet Stack & Summary ─────────────────────────────── */}
          <div className="lg:col-span-4 flex flex-col gap-6">
            <div className="bg-card border border-border-light rounded-3xl p-8 flex flex-col items-center">
              
              <div
                className="relative w-full max-w-sm select-none"
                style={{ height: '250px' }}
                onWheel={handleWheel}
                onMouseEnter={() => setIsHovered(true)}
                onMouseLeave={() => setIsHovered(false)}
              >
                {paymentMethods.map((method: any, index: number) => {
                  const config = CHANNEL_CONFIG[method.provider] || CHANNEL_CONFIG['cash'];
                  const Icon = config.Icon;
                  const offset = index - activeIndex;
                  const isActive = offset === 0;

                  const wrappedOffset = ((offset + paymentMethods.length) % paymentMethods.length);
                  const displayOffset = wrappedOffset <= Math.floor(paymentMethods.length / 2)
                    ? wrappedOffset
                    : wrappedOffset - paymentMethods.length;

                  const absOffset = Math.abs(displayOffset);
                  
                  // Fanning logic: when hovered, increase the Y gap between cards
                  const fanSpread = isHovered ? 25 : 14; 
                  const y = isActive ? 40 : 40 + absOffset * fanSpread;
                  const scale = isActive ? 1.03 : Math.max(0.78, 0.95 - absOffset * 0.055);
                  const opacity = isActive ? 1 : Math.max(0.3, 0.85 - absOffset * 0.2);
                  const zIndex = isActive ? 50 : 50 - absOffset * 5;

                  return (
                    <motion.div
                      key={method.id}
                      onClick={() => setActiveIndex(index)}
                      animate={{ y, scale, zIndex, opacity }}
                      transition={{ type: 'spring', stiffness: 340, damping: 34, mass: 0.75 }}
                      className={`absolute top-0 left-0 w-full h-[200px] rounded-[24px] p-7 cursor-pointer border ${config.border} shadow-2xl flex flex-col justify-between overflow-hidden card-gradient-animated`}
                      style={{ background: config.gradient }}
                    >
                      <div className="absolute inset-0 bg-gradient-to-b from-white/10 to-transparent pointer-events-none rounded-[24px]" />
                      <div className="absolute -top-10 -right-10 w-40 h-40 bg-white/10 rounded-full blur-2xl pointer-events-none" />

                      {isActive && (
                        <motion.div
                          initial={{ scale: 0.8, opacity: 0.25 }}
                          animate={{ scale: 1.8, opacity: 0 }}
                          transition={{ duration: 2.5, ease: 'easeOut', repeat: Infinity, repeatDelay: 1.5 }}
                          className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-20 h-20 bg-white/20 rounded-full pointer-events-none"
                        />
                      )}

                      <div className="relative z-10 flex justify-between items-start">
                        <div className="flex items-center gap-3">
                          <div className="w-8 h-8 rounded-lg bg-white/20 flex items-center justify-center">
                            <Icon className="w-4 h-4 text-text-primary" />
                          </div>
                          <span className="text-text-primary font-semibold tracking-wide drop-shadow">{method.display_name}</span>
                        </div>
                        {method.is_primary ? (
                          <div className="px-3 py-1 rounded-full bg-surface text-text-primary text-xs font-medium border border-white/20 backdrop-blur-sm">
                            Primary
                          </div>
                        ) : null}
                      </div>

                      <div className="relative z-10">
                        <p className="text-text-primary/70 text-xs mb-1 uppercase tracking-wider">
                          {method.type.replace('_', ' ')}
                        </p>
                        
                        {/* Only show "Today's Collections" if active */}
                        {isActive ? (
                          <div className="flex items-end justify-between mt-2">
                            <div>
                              <h2 className="text-2xl font-bold text-text-primary tracking-tight drop-shadow-sm">
                                {formatCurrency(activeTodayCollected)}
                              </h2>
                            </div>
                            <div className="text-right">
                              <p className="text-text-primary font-bold text-xl">{activeTodayCount}</p>
                            </div>
                          </div>
                        ) : (
                          <div className="flex items-end justify-between mt-2">
                            <div className="h-8 flex items-center">
                              <span className="text-text-primary/40 text-sm italic">Select to view</span>
                            </div>
                          </div>
                        )}
                        
                        {method.account_identifier && (
                          <p className="text-text-primary/40 font-mono text-xs mt-3 tracking-[0.2em]">{method.account_identifier}</p>
                        )}
                      </div>
                    </motion.div>
                  );
                })}
              </div>

              {/* Scroll controls */}
              <div className="flex items-center gap-4 mt-6">
                <button
                  onClick={scrollPrev}
                  className="w-8 h-8 rounded-full bg-card border border-border-light flex items-center justify-center hover:bg-white/10 transition-colors"
                >
                  <ChevronLeft className="w-4 h-4 text-text-primary/70" />
                </button>
                <div className="flex items-center gap-2">
                  {paymentMethods.map((m: any, i: number) => (
                    <button
                      key={m.id}
                      onClick={() => setActiveIndex(i)}
                      className={`h-1.5 rounded-full transition-all duration-300 ${
                        i === activeIndex ? 'w-6 bg-[#6C5CE7]' : 'w-1.5 bg-white/20 hover:bg-white/40'
                      }`}
                    />
                  ))}
                </div>
                <button
                  onClick={scrollNext}
                  className="w-8 h-8 rounded-full bg-card border border-border-light flex items-center justify-center hover:bg-white/10 transition-colors"
                >
                  <ChevronRight className="w-4 h-4 text-text-primary/70" />
                </button>
              </div>

              {/* Context Action Buttons */}
              <div className="grid grid-cols-2 gap-3 w-full mt-6">
                <button
                  onClick={() => setIsRequestModalOpen(true)}
                  className="flex items-center justify-center gap-2 p-3.5 rounded-2xl bg-[#6C5CE7]/10 border border-[#6C5CE7]/30 hover:bg-[#6C5CE7]/20 transition-colors text-[#A29BFE] font-medium text-sm"
                >
                  <ArrowUpRight className="w-4 h-4" />
                  Request
                </button>
                <button
                  onClick={handleSettingsClick}
                  className="flex items-center justify-center gap-2 p-3.5 rounded-2xl bg-card border border-border-light hover:bg-white/10 transition-colors text-text-primary font-medium text-sm"
                >
                  <Settings className="w-4 h-4 text-text-primary/70" />
                  Settings
                </button>
              </div>

              {/* Add Payment Method Button */}
              {paymentMethods.length === 0 && (
                <button
                  onClick={handleAddPaymentMethod}
                  className="flex items-center justify-center gap-2 p-3.5 rounded-2xl bg-[#2F7A5C]/10 border border-[#2F7A5C]/30 hover:bg-[#2F7A5C]/20 transition-colors text-[#2F7A5C] font-medium text-sm w-full mt-3"
                >
                  <Plus className="w-4 h-4" />
                  Add Payment Method
                </button>
              )}

              {/* Deposit Settings Button */}
              <button
                onClick={handleOpenDepositModal}
                className="flex items-center justify-center gap-2 p-3.5 rounded-2xl bg-[#FFD700]/10 border border-[#FFD700]/30 hover:bg-[#FFD700]/20 transition-colors text-[#FFD700] font-medium text-sm w-full mt-3"
              >
                <Settings className="w-4 h-4" />
                Deposit Policy
              </button>
            </div>
          </div>

          {/* ── Main content: Ledger Table ────────────────────────────── */}
          <div className="lg:col-span-8">
            <LedgerTable transactions={transactions} />
          </div>
        </div>

        {/* ── Bottom: Summary + Settlements ─────────────────────────────────── */}
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-8">
          
          <div className="lg:col-span-8 bg-card border border-border-light rounded-3xl p-8">
            <div className="flex items-center justify-between mb-8">
              <h2 className="text-xl font-bold text-text-primary tracking-tight">Today's Summary</h2>
              <button className="flex items-center gap-2 text-sm font-medium text-text-secondary bg-card px-4 py-2 rounded-full border border-border-light hover:text-text-primary transition-colors">
                Today <ArrowDownRight className="w-3 h-3" />
              </button>
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-6">
              {[
                { label: 'Gross Received', value: formatCurrency(summary?.total_received || 0), trend: '+18%', up: true,  Icon: Banknote,       color: 'bg-text-secondary/20 text-text-secondary' },
                { label: 'Net Profit',     value: formatCurrency(summary?.total_net_received || 0), trend: '+20%', up: true,  Icon: Wallet,         color: 'bg-[#6C5CE7]/20 text-[#6C5CE7]'   },
                { label: 'Transactions',   value: summary?.transaction_count || 0,              trend: '+12%', up: true,  Icon: CreditCard,     color: 'bg-blue-500/20 text-blue-400'   },
                { label: 'Avg Sale',       value: formatCurrency(summary?.average_sale || 0),   trend: '-5%',  up: false, Icon: Clock,          color: 'bg-orange-500/20 text-orange-400'},
              ].map(stat => (
                <div key={stat.label}>
                  <div className={`w-8 h-8 rounded-lg flex items-center justify-center mb-3 ${stat.color}`}>
                    <stat.Icon className="w-4 h-4" />
                  </div>
                  <p className="text-text-secondary text-sm mb-1">{stat.label}</p>
                  <h3 className="text-xl font-bold text-text-primary mb-2">{stat.value}</h3>
                </div>
              ))}
            </div>
          </div>

          <div className="lg:col-span-4 bg-card border border-border-light rounded-3xl p-8">
            <div className="flex items-center justify-between mb-8">
              <h2 className="text-xl font-bold text-text-primary tracking-tight">Settlements</h2>
            </div>
            
            {settlements.length === 0 ? (
              <div className="bg-card border border-border-light rounded-2xl p-6 text-center text-text-secondary">
                No pending settlements.
              </div>
            ) : (
              <div className="bg-card border border-border-light rounded-2xl p-6">
                <div className="flex items-center gap-3 mb-6">
                  <div className="w-8 h-8 rounded-full bg-[#FFD700] flex items-center justify-center">
                    <span className="text-obsidian text-xs font-bold">MTN</span>
                  </div>
                  <h4 className="text-text-primary font-medium">Next Payout</h4>
                </div>
                <div className="flex justify-between items-end">
                  <div>
                    <p className="text-text-secondary text-sm mb-1">Status</p>
                    <p className="text-emerald-400 font-medium">Processing</p>
                  </div>
                  <div className="text-right">
                    <p className="text-text-secondary text-sm mb-1">Estimated Amount</p>
                    <p className="text-xl font-bold text-text-primary">{formatCurrency(settlements[0]?.amount || 0)}</p>
                  </div>
                </div>
              </div>
            )}
          </div>
        </div>
      </div>

      <RequestPaymentModal
        isOpen={isRequestModalOpen}
        onClose={() => setIsRequestModalOpen(false)}
        preselectedMethod={activeMethod.provider}
        onSuccess={(tx) => {
          setIsRequestModalOpen(false);
        }}
      />
      
      <AddMethodWizard
        isOpen={isWizardOpen}
        onClose={() => setIsWizardOpen(false)}
        providerId={providerId || ''}
      />

      {/* Settings Modal */}
      {isSettingsModalOpen && (
        <div className="fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4">
          <motion.div
            initial={{ opacity: 0, scale: 0.95 }}
            animate={{ opacity: 1, scale: 1 }}
            className="bg-[#0c0c0c] border border-white/10 rounded-2xl p-6 w-full max-w-lg"
          >
            <h2 className="text-xl font-semibold text-white mb-6">
              Configure {activeMethod?.display_name}
            </h2>

            {verificationSuccess && (
              <div className="mb-4 p-3 bg-green-500/20 border border-green-500/30 rounded-lg text-green-400 text-sm">
                ✓ Credentials verified successfully! Click Save to persist them.
              </div>
            )}

            <div className="space-y-4">
              <div>
                <label className="block text-white/70 text-sm mb-2">Merchant ID (API User)</label>
                <input
                  type="text"
                  value={settingsFormData.merchant_id}
                  onChange={(e) => setSettingsFormData({ ...settingsFormData, merchant_id: e.target.value })}
                  placeholder="Your merchant ID from MTN developer portal"
                  className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                />
              </div>

              <div>
                <label className="block text-white/70 text-sm mb-2">API Key</label>
                <input
                  type="password"
                  value={settingsFormData.api_key}
                  onChange={(e) => setSettingsFormData({ ...settingsFormData, api_key: e.target.value })}
                  placeholder="Your MTN API key (used for authentication)"
                  className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                />
              </div>

              <div>
                <label className="block text-white/70 text-sm mb-2">Subscription Key</label>
                <input
                  type="password"
                  value={settingsFormData.api_subscription_key}
                  onChange={(e) => setSettingsFormData({ ...settingsFormData, api_subscription_key: e.target.value })}
                  placeholder="Your MTN subscription key (Ocp-Apim-Subscription-Key header)"
                  className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                />
              </div>

              <div>
                <label className="block text-white/70 text-sm mb-2">API Secret (Optional)</label>
                <input
                  type="password"
                  value={settingsFormData.api_secret}
                  onChange={(e) => setSettingsFormData({ ...settingsFormData, api_secret: e.target.value })}
                  placeholder="Your MTN API secret (if required)"
                  className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                />
              </div>

              <div>
                <label className="block text-white/70 text-sm mb-2">Environment</label>
                <select
                  value={settingsFormData.environment}
                  onChange={(e) => setSettingsFormData({ ...settingsFormData, environment: e.target.value })}
                  className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                >
                  <option value="sandbox">Sandbox (Testing)</option>
                  <option value="production">Production (Live)</option>
                </select>
              </div>
            </div>

            <div className="flex gap-3 mt-6">
              <button
                onClick={() => setIsSettingsModalOpen(false)}
                className="flex-1 px-4 py-2 bg-white/[0.05] hover:bg-white/[0.1] border border-white/10 rounded-lg text-white transition-colors"
              >
                Cancel
              </button>
              <button
                onClick={handleVerifyCredentials}
                disabled={verifying}
                className="flex-1 px-4 py-2 bg-blue-500/20 hover:bg-blue-500/30 border border-blue-500/30 rounded-lg text-blue-400 transition-colors disabled:opacity-50"
              >
                {verifying ? 'Verifying...' : 'Verify'}
              </button>
              <button
                onClick={handleSaveSettings}
                className="flex-1 px-4 py-2 bg-gradient-to-r from-[#FFD700] to-[#C9A227] text-black rounded-lg font-semibold hover:opacity-90 transition-opacity"
              >
                Save
              </button>
            </div>
          </motion.div>
        </div>
      )}

      {/* Add Payment Method Modal */}
      {isAddModalOpen && (
        <div className="fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4">
          <motion.div
            initial={{ opacity: 0, scale: 0.95 }}
            animate={{ opacity: 1, scale: 1 }}
            className="bg-[#0c0c0c] border border-white/10 rounded-2xl p-6 w-full max-w-lg"
          >
            <h2 className="text-xl font-semibold text-white mb-6">
              Add Payment Method
            </h2>

            {addVerificationSuccess && (
              <div className="mb-4 p-3 bg-green-500/20 border border-green-500/30 rounded-lg text-green-400 text-sm">
                ✓ Payment method added successfully!
              </div>
            )}

            <div className="space-y-4">
              <div>
                <label className="block text-white/70 text-sm mb-2">Provider</label>
                <select
                  value={addFormData.provider}
                  onChange={(e) => setAddFormData({ ...addFormData, provider: e.target.value })}
                  className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                >
                  <option value="mtn_momo">MTN MoMo</option>
                  <option value="airtel_money">Airtel Money</option>
                  <option value="flutterwave">Flutterwave</option>
                  <option value="cash">Cash</option>
                </select>
              </div>

              <div>
                <label className="block text-white/70 text-sm mb-2">Display Name</label>
                <input
                  type="text"
                  value={addFormData.display_name}
                  onChange={(e) => setAddFormData({ ...addFormData, display_name: e.target.value })}
                  placeholder="e.g., MTN Mobile Money"
                  className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                />
              </div>

              {(addFormData.provider === 'mtn_momo' || addFormData.provider === 'airtel_money') && (
                <>
                  <div>
                    <label className="block text-white/70 text-sm mb-2">Merchant ID (API User)</label>
                    <input
                      type="text"
                      value={addFormData.merchant_id}
                      onChange={(e) => setAddFormData({ ...addFormData, merchant_id: e.target.value })}
                      placeholder="Your merchant ID from provider portal"
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    />
                  </div>

                  <div>
                    <label className="block text-white/70 text-sm mb-2">API Key</label>
                    <input
                      type="password"
                      value={addFormData.api_key}
                      onChange={(e) => setAddFormData({ ...addFormData, api_key: e.target.value })}
                      placeholder="Your API key"
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    />
                  </div>

                  <div>
                    <label className="block text-white/70 text-sm mb-2">Subscription Key</label>
                    <input
                      type="password"
                      value={addFormData.api_subscription_key}
                      onChange={(e) => setAddFormData({ ...addFormData, api_subscription_key: e.target.value })}
                      placeholder="Your subscription key"
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    />
                  </div>

                  <div>
                    <label className="block text-white/70 text-sm mb-2">API Secret (Optional)</label>
                    <input
                      type="password"
                      value={addFormData.api_secret}
                      onChange={(e) => setAddFormData({ ...addFormData, api_secret: e.target.value })}
                      placeholder="Your API secret (if required)"
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    />
                  </div>

                  <div>
                    <label className="block text-white/70 text-sm mb-2">Environment</label>
                    <select
                      value={addFormData.environment}
                      onChange={(e) => setAddFormData({ ...addFormData, environment: e.target.value })}
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    >
                      <option value="sandbox">Sandbox</option>
                      <option value="production">Production</option>
                    </select>
                  </div>
                </>
              )}
            </div>

            <div className="flex gap-3 mt-6">
              <button
                onClick={() => setIsAddModalOpen(false)}
                className="flex-1 px-4 py-2 rounded-lg bg-white/10 text-white hover:bg-white/20 transition-colors"
              >
                Cancel
              </button>
              <button
                onClick={handleVerifyAddCredentials}
                disabled={addVerifying}
                className="flex-1 px-4 py-2 rounded-lg bg-[#6C5CE7] text-white hover:bg-[#5B4BC4] transition-colors disabled:opacity-50"
              >
                {addVerifying ? 'Verifying...' : 'Add & Verify'}
              </button>
            </div>
          </motion.div>
        </div>
      )}

      {/* Deposit Policy Settings Modal */}
      {isDepositModalOpen && (
        <div className="fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4">
          <motion.div
            initial={{ opacity: 0, scale: 0.95 }}
            animate={{ opacity: 1, scale: 1 }}
            className="bg-[#0c0c0c] border border-white/10 rounded-2xl p-6 w-full max-w-lg"
          >
            <h2 className="text-xl font-semibold text-white mb-6">
              Deposit Policy Settings
            </h2>

            <div className="space-y-4">
              <div className="flex items-center justify-between">
                <label className="text-white/70 text-sm">Require deposits for bookings</label>
                <button
                  onClick={() => setDepositFormData({ ...depositFormData, booking_deposit_enabled: !depositFormData.booking_deposit_enabled })}
                  className={`w-12 h-6 rounded-full transition-colors ${depositFormData.booking_deposit_enabled ? 'bg-[#6C5CE7]' : 'bg-white/20'}`}
                >
                  <div className={`w-5 h-5 rounded-full bg-white transition-transform ${depositFormData.booking_deposit_enabled ? 'translate-x-6' : 'translate-x-0.5'}`} />
                </button>
              </div>

              {depositFormData.booking_deposit_enabled && (
                <>
                  <div>
                    <label className="block text-white/70 text-sm mb-2">Deposit Type</label>
                    <select
                      value={depositFormData.deposit_type}
                      onChange={(e) => setDepositFormData({ ...depositFormData, deposit_type: e.target.value })}
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    >
                      <option value="percentage">Percentage</option>
                      <option value="fixed">Fixed Amount</option>
                    </select>
                  </div>

                  <div>
                    <label className="block text-white/70 text-sm mb-2">
                      {depositFormData.deposit_type === 'percentage' ? 'Deposit Percentage' : 'Deposit Amount (UGX)'}
                    </label>
                    <input
                      type="number"
                      value={depositFormData.deposit_value}
                      onChange={(e) => setDepositFormData({ ...depositFormData, deposit_value: Number(e.target.value) })}
                      placeholder={depositFormData.deposit_type === 'percentage' ? '30' : '10000'}
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    />
                  </div>

                  <div>
                    <label className="block text-white/70 text-sm mb-2">Require deposit for</label>
                    <select
                      value={depositFormData.deposit_required_for}
                      onChange={(e) => setDepositFormData({ ...depositFormData, deposit_required_for: e.target.value })}
                      className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                    >
                      <option value="all">All bookings</option>
                      <option value="above">Services above minimum amount</option>
                    </select>
                  </div>

                  {depositFormData.deposit_required_for === 'above' && (
                    <div>
                      <label className="block text-white/70 text-sm mb-2">Minimum service amount (UGX)</label>
                      <input
                        type="number"
                        min={0}
                        value={depositFormData.deposit_min_service_amount}
                        onChange={(e) => setDepositFormData({ ...depositFormData, deposit_min_service_amount: Number(e.target.value) })}
                        placeholder="0"
                        className="w-full bg-white/[0.05] border border-white/10 rounded-lg px-4 py-2 text-white focus:outline-none focus:border-[#FFD700]"
                      />
                    </div>
                  )}
                </>
              )}
            </div>

            <div className="flex gap-3 mt-6">
              <button
                onClick={() => setIsDepositModalOpen(false)}
                className="flex-1 px-4 py-2 rounded-lg bg-white/10 text-white hover:bg-white/20 transition-colors"
              >
                Cancel
              </button>
              <button
                onClick={handleSaveDepositSettings}
                className="flex-1 px-4 py-2 rounded-lg bg-[#6C5CE7] text-white hover:bg-[#5B4BC4] transition-colors"
              >
                Save Settings
              </button>
            </div>
          </motion.div>
        </div>
      )}
    </DashboardLayout>
  );
}
