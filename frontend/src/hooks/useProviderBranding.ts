import { useBrand } from '@/contexts/BrandContext';

export function useProviderBranding() {
  const { brand, isLoading, error, refetch } = useBrand();

  if (!brand) {
    return {
      provider: null,
      colors: null,
      experience: null,
      isLoading,
      error,
      refetch,
      isWhiteLabel: false,
    };
  }

  return {
    // The brand-experience contract returns the business identity under
    // `provider`; older payloads used `salon`. Accept both so the workspace
    // header shows the real business name instead of the fallback.
    provider: brand.salon ?? brand.provider ?? null,
    colors: brand.colors,
    experience: brand.experience,
    brand: brand.brand,
    isLoading,
    error,
    refetch,
    isWhiteLabel: brand.brand.white_label_enabled,
  };
}
