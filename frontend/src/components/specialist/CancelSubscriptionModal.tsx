'use client';

import { motion, AnimatePresence } from 'framer-motion';
import { 
  AlertTriangle, 
  X, 
  Check, 
  Loader2
} from 'lucide-react';
import { useState } from 'react';

interface CancelSubscriptionModalProps {
  isOpen: boolean;
  onClose: () => void;
  renewsAt?: string;
  isTrialing?: boolean;
}

const CANCEL_REASONS = [
  'Too expensive',
  'Not using features enough',
  'Found alternative solution',
  'Temporary break from practice',
  'Technical issues',
  'Other',
];

export default function CancelSubscriptionModal({ 
  isOpen, 
  onClose, 
  renewsAt,
  isTrialing 
}: CancelSubscriptionModalProps) {
  const [step, setStep] = useState<'warning' | 'reason' | 'confirm' | 'processing' | 'success'>('warning');
  const [selectedReason, setSelectedReason] = useState<string>('');
  const [feedback, setFeedback] = useState('');

  if (!isOpen) return null;

  const handleContinue = () => {
    if (step === 'warning') {
      setStep('reason');
    } else if (step === 'reason') {
      setStep('confirm');
    } else if (step === 'confirm') {
      setStep('processing');
      // Simulate API call
      setTimeout(() => {
        setStep('success');
      }, 2000);
    }
  };

  const handleClose = () => {
    setStep('warning');
    setSelectedReason('');
    setFeedback('');
    onClose();
  };

  return (
    <AnimatePresence>
      {isOpen && (
        <>
          {/* Backdrop */}
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            onClick={handleClose}
            className="fixed inset-0 bg-[var(--overlay)] backdrop-blur-sm z-50"
          />

          {/* Modal */}
          <motion.div
            initial={{ opacity: 0, scale: 0.95, y: 20 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.95, y: 20 }}
            className="fixed inset-0 z-50 flex items-center justify-center p-4"
          >
            <div className="bg-panel border border-edge-soft rounded-2xl max-w-lg w-full">
              {step === 'warning' && (
                <div className="p-6 space-y-6">
                  {/* Header */}
                  <div className="flex items-start justify-between">
                    <div className="flex items-center gap-4">
                      <div className="w-14 h-14 rounded-full bg-bad/15 flex items-center justify-center">
                        <AlertTriangle className="w-7 h-7 text-bad" />
                      </div>
                      <div>
                        <h2 className="text-2xl font-bold text-ink">
                          Cancel Subscription?
                        </h2>
                        <p className="text-ink-soft">
                          {isTrialing ? 'End your trial early' : 'You will lose access to Pro features'}
                        </p>
                      </div>
                    </div>
                    <button
                      onClick={handleClose}
                      className="p-2 rounded-lg hover:bg-panel-2 text-ink-soft cursor-pointer"
                    >
                      <X className="w-5 h-5" />
                    </button>
                  </div>

                  {/* Warning Content */}
                  <div className="bg-bad/10 border border-bad/20 rounded-xl p-4 space-y-3">
                    <div className="flex items-start gap-3">
                      <AlertTriangle className="w-5 h-5 text-bad shrink-0 mt-0.5" />
                      <div className="space-y-2">
                        <p className="font-medium text-ink">
                          {isTrialing 
                            ? 'Your trial will end immediately'
                            : 'Your subscription will end at the current billing period'
                          }
                        </p>
                        {!isTrialing && renewsAt && (
                          <p className="text-sm text-ink-soft">
                            You will continue to have access until {new Date(renewsAt).toLocaleDateString()}
                          </p>
                        )}
                        <p className="text-sm text-ink-soft">
                          After cancellation, you will lose access to:
                        </p>
                        <ul className="text-sm text-ink-soft space-y-1 ml-4">
                          <li>• Career tracking & milestones</li>
                          {/* CE-1: Intelligence benefit hidden until its backend ships. */}
                          <li>• Revenue tracking & reports</li>
                          <li>• Growth goals & achievements</li>
                        </ul>
                      </div>
                    </div>
                  </div>

                  {/* Actions */}
                  <div className="flex items-center gap-3">
                    <button
                      onClick={handleClose}
                      className="flex-1 py-3 border border-edge-soft rounded-xl font-semibold text-ink hover:bg-panel-2 transition-colors cursor-pointer"
                    >
                      Keep Subscription
                    </button>
                    <button
                      onClick={handleContinue}
                      className="flex-1 py-3 bg-bad text-white rounded-xl font-semibold hover:brightness-110 transition-all cursor-pointer"
                    >
                      Continue
                    </button>
                  </div>
                </div>
              )}

              {step === 'reason' && (
                <div className="p-6 space-y-6">
                  <div className="flex items-start justify-between">
                    <div>
                      <h2 className="text-2xl font-bold text-ink">
                        Why are you leaving?
                      </h2>
                      <p className="text-ink-soft">
                        Help us improve by sharing your reason
                      </p>
                    </div>
                    <button
                      onClick={handleClose}
                      className="p-2 rounded-lg hover:bg-panel-2 text-ink-soft cursor-pointer"
                    >
                      <X className="w-5 h-5" />
                    </button>
                  </div>

                  <div className="space-y-3">
                    {CANCEL_REASONS.map((reason) => (
                      <button
                        key={reason}
                        onClick={() => setSelectedReason(reason)}
                        className={`w-full p-4 rounded-xl text-left transition-colors cursor-pointer ${
                          selectedReason === reason
                            ? 'bg-bad/10 border-2 border-bad/30'
                            : 'bg-panel-2 border-2 border-transparent hover:border-edge-soft'
                        }`}
                      >
                        <div className="flex items-center justify-between">
                          <span className="text-ink">{reason}</span>
                          {selectedReason === reason && (
                            <Check className="w-5 h-5 text-bad" />
                          )}
                        </div>
                      </button>
                    ))}
                  </div>

                  <div>
                    <label className="block text-sm font-medium text-ink mb-2">
                      Additional feedback (optional)
                    </label>
                    <textarea
                      value={feedback}
                      onChange={(e) => setFeedback(e.target.value)}
                      placeholder="Tell us more about your experience..."
                      rows={3}
                      className="w-full bg-panel-2 border border-edge-soft rounded-xl px-4 py-3 text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all"
                    />
                  </div>

                  <div className="flex items-center gap-3">
                    <button
                      onClick={() => setStep('warning')}
                      className="flex-1 py-3 border border-edge-soft rounded-xl font-semibold text-ink hover:bg-panel-2 transition-colors cursor-pointer"
                    >
                      Back
                    </button>
                    <button
                      onClick={handleContinue}
                      disabled={!selectedReason}
                      className="flex-1 py-3 bg-bad text-white rounded-xl font-semibold hover:brightness-110 transition-all disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                    >
                      Continue
                    </button>
                  </div>
                </div>
              )}

              {step === 'confirm' && (
                <div className="p-6 space-y-6">
                  <div className="flex items-start justify-between">
                    <div>
                      <h2 className="text-2xl font-bold text-ink">
                        Confirm Cancellation
                      </h2>
                      <p className="text-ink-soft">
                        This action cannot be undone
                      </p>
                    </div>
                    <button
                      onClick={handleClose}
                      className="p-2 rounded-lg hover:bg-panel-2 text-ink-soft cursor-pointer"
                    >
                      <X className="w-5 h-5" />
                    </button>
                  </div>

                  <div className="bg-panel-2 rounded-xl p-4 space-y-3">
                    <div className="flex items-center justify-between">
                      <span className="text-ink-soft">Reason</span>
                      <span className="font-medium text-ink">{selectedReason}</span>
                    </div>
                    {feedback && (
                      <div className="flex items-start justify-between">
                        <span className="text-ink-soft">Feedback</span>
                        <span className="font-medium text-ink text-right max-w-[200px]">{feedback}</span>
                      </div>
                    )}
                    <div className="flex items-center justify-between">
                      <span className="text-ink-soft">Effective date</span>
                      <span className="font-medium text-ink">
                        {isTrialing ? 'Immediately' : renewsAt ? new Date(renewsAt).toLocaleDateString() : 'End of billing period'}
                      </span>
                    </div>
                  </div>

                  <div className="flex items-center gap-3">
                    <button
                      onClick={() => setStep('reason')}
                      className="flex-1 py-3 border border-edge-soft rounded-xl font-semibold text-ink hover:bg-panel-2 transition-colors cursor-pointer"
                    >
                      Back
                    </button>
                    <button
                      onClick={handleContinue}
                      className="flex-1 py-3 bg-bad text-white rounded-xl font-semibold hover:brightness-110 transition-all cursor-pointer"
                    >
                      Confirm Cancellation
                    </button>
                  </div>
                </div>
              )}

              {step === 'processing' && (
                <div className="p-12 text-center space-y-4">
                  <Loader2 className="w-12 h-12 text-brand-ink animate-spin mx-auto" />
                  <h2 className="text-xl font-bold text-ink">Processing cancellation...</h2>
                  <p className="text-ink-soft">Please wait while we update your subscription</p>
                </div>
              )}

              {step === 'success' && (
                <div className="p-12 text-center space-y-6">
                  <div className="w-16 h-16 rounded-full bg-ok/20 flex items-center justify-center mx-auto">
                    <Check className="w-8 h-8 text-ok" />
                  </div>
                  <div>
                    <h2 className="text-2xl font-bold text-ink mb-2">Subscription Cancelled</h2>
                    <p className="text-ink-soft">
                      {isTrialing 
                        ? 'Your trial has ended. You can still use Free features.'
                        : `Your subscription will end on ${renewsAt ? new Date(renewsAt).toLocaleDateString() : 'the end of your billing period'}. You can continue using Free features.`
                      }
                    </p>
                  </div>
                  <button
                    onClick={handleClose}
                    className="w-full py-3 bg-brand text-on-brand rounded-xl font-semibold hover:brightness-110 transition-all cursor-pointer"
                  >
                    Got it
                  </button>
                </div>
              )}
            </div>
          </motion.div>
        </>
      )}
    </AnimatePresence>
  );
}
