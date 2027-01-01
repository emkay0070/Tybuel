'use client';

import { useEffect, useState } from 'react';
import { useParams } from 'next/navigation';
import { Loader2 } from 'lucide-react';
import { apiClient } from '@/lib/api-client';

// Import the booking page content component as a named export
import { BookingPageContent } from '@/app/book/page';

export default function SalonBookingPage() {
  const params = useParams();
  const slug = params.slug as string;

  const [salon, setSalon] = useState<any>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    async function loadSalon() {
      if (!slug) return;

      try {
        setLoading(true);
        const provider = await apiClient.getPublicProviderExperience(slug);
        if (!provider?.id || provider.slug !== slug) {
          throw new Error('Public business context is unavailable');
        }
        setSalon({
          ...provider,
          display_name: provider.display_name || provider.name,
          active: true,
          status: 'active',
        });
      } catch (err: any) {
        console.error('Failed to load salon:', err);
        setError('Salon not found');
      } finally {
        setLoading(false);
      }
    }

    loadSalon();
  }, [slug]);

  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas">
        <Loader2 className="w-10 h-10 text-brand-ink animate-spin" />
      </div>
    );
  }

  if (error || !salon) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-canvas text-ink">
        <p className="text-xl font-display">{error || 'Salon not found'}</p>
      </div>
    );
  }

  // Render the booking component with preloaded salon data
  return <BookingPageContent preloadedProvider={salon} />;
}
