'use client';

import { KpiWatermark } from '@/components/ui/KpiWatermark';
import { motion } from 'framer-motion';
import { Calendar, CheckCircle, Clock, XCircle, Users } from 'lucide-react';

interface BookingStatsProps {
  totalBookings: number;
  confirmed: number;
  waiting: number;
  inService: number;
  cancelled: number;
}

export default function BookingStats({
  totalBookings,
  confirmed,
  waiting,
  inService,
  cancelled
}: BookingStatsProps) {
  const stats = [
    { 
      label: "Today's Bookings", 
      value: totalBookings, 
      icon: Calendar, 
      tone: 'primary'
    },
    { 
      label: 'Confirmed', 
      value: confirmed, 
      icon: CheckCircle, 
      tone: 'success'
    },
    { 
      label: 'Waiting', 
      value: waiting, 
      icon: Clock, 
      tone: 'attention'
    },
    { 
      label: 'In Service', 
      value: inService, 
      icon: Users, 
      tone: 'information'
    },
    { 
      label: 'Cancelled', 
      value: cancelled, 
      icon: XCircle, 
      tone: 'negative'
    },
  ];

  return (
    <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
      {stats.map((stat, index) => (
        <motion.div
          key={stat.label}
          initial={{ opacity: 0, y: 10 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: index * 0.1 }}
          data-kpi={stat.tone} className="relative isolate rounded-2xl p-4"
        >
          <KpiWatermark icon={stat.icon}/>
          <div className="flex items-center gap-3">
            <div className="kpi-symbol rounded-xl p-2">
              <stat.icon className="w-5 h-5" />
            </div>
            <div>
              <p className="text-text-secondary text-xs">{stat.label}</p>
              <p className="text-xl font-bold text-text-primary">{stat.value}</p>
            </div>
          </div>
        </motion.div>
      ))}
    </div>
  );
}
