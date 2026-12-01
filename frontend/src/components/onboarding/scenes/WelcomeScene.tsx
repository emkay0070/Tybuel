'use client';

import { useOnboarding } from '@/contexts/OnboardingContext';
import { motion } from 'framer-motion';
import { ArrowRight } from 'lucide-react';
import TybuelLogo from '@/components/ui/TybuelLogo';
import { ThemeToggleButton } from '@/components/ui/ThemeToggleButton';

export default function WelcomeScene() {
  const { goNext } = useOnboarding();

  return (
    <div className="fixed inset-0 flex items-center justify-center overflow-hidden z-50 bg-[#050112]">
      {/* Background image */}
      <div
        className="absolute inset-0 bg-cover bg-center bg-no-repeat"
        style={{ backgroundImage: `url('/images/salon-auth.jpg')` }}
      />
      <div className="absolute inset-0 bg-gradient-to-br from-[#050112]/80 via-[#0F0224]/65 to-[#050112]/90" />
      <div className="absolute inset-0 bg-gradient-to-t from-[#050112]/95 via-transparent to-[#050112]/50" />

      <div className="absolute top-6 right-6 z-20">
        <ThemeToggleButton size="sm" tone="light" />
      </div>

      <div className="relative z-10 text-center px-8 w-full h-full flex flex-col items-center justify-center">
        <motion.div
          initial={{ opacity: 0, y: 30 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ duration: 0.9, ease: [0.16, 1, 0.3, 1] }}
          className="w-full"
        >
          {/* Logo */}
          <div className="flex justify-center mb-10">
            <TybuelLogo size="lg" showTagline showTrademark animated tone="light" />
          </div>

          {/* Headline */}
          <h1 className="font-display text-5xl md:text-7xl font-bold text-[#F9F6FF] mb-6 leading-[1.05]">
            Let&apos;s create<br />
            <span className="bg-gradient-to-r from-[#D5A2FE] via-[#AD61F9] to-[#7C1CF0] bg-clip-text text-transparent">
              your space.
            </span>
          </h1>

          <p className="text-xl md:text-2xl text-[#CDB7F6] mb-14 leading-relaxed max-w-2xl mx-auto">
            A guided 4-minute setup. We&apos;ll have you fully operational before the coffee gets cold.
          </p>

          <motion.button
            initial={{ opacity: 0, y: 16 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.5, duration: 0.6, ease: [0.16, 1, 0.3, 1] }}
            onClick={goNext}
            className="group inline-flex items-center gap-3 px-8 py-4 bg-gradient-to-r from-[#7C1CF0] to-[#3A0299] text-white rounded-2xl font-semibold text-lg hover:brightness-110 active:scale-[0.97] transition-all duration-300 shadow-2xl shadow-[#7C1CF0]/35 cursor-pointer"
          >
            Start building
            <ArrowRight className="w-5 h-5 group-hover:translate-x-1 transition-transform duration-300" />
          </motion.button>
        </motion.div>
      </div>
    </div>
  );
}
