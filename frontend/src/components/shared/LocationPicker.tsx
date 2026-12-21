'use client';

import { useState, useCallback, useEffect, useRef } from 'react';
import Map, {
  Marker,
  Popup,
  NavigationControl,
  FullscreenControl,
  ScaleControl,
  GeolocateControl,
  ViewStateChangeEvent,
} from 'react-map-gl/mapbox';
import 'mapbox-gl/dist/mapbox-gl.css';
import { MapPin, Search, X, Loader2, Check } from 'lucide-react';

const MAPBOX_TOKEN = process.env.NEXT_PUBLIC_MAPBOX_TOKEN;

const DEFAULT_LAT = 0.3476;
const DEFAULT_LNG = 32.5825;

const MAP_STYLES = [
  { id: 'streets-v12', name: 'Streets', url: 'mapbox://styles/mapbox/streets-v12' },
  { id: 'dark-v11', name: 'Dark', url: 'mapbox://styles/mapbox/dark-v11' },
  { id: 'light-v11', name: 'Light', url: 'mapbox://styles/mapbox/light-v11' },
  { id: 'satellite-v9', name: 'Satellite', url: 'mapbox://styles/mapbox/satellite-v9' },
  { id: 'satellite-streets-v12', name: 'Satellite + Labels', url: 'mapbox://styles/mapbox/satellite-streets-v12' },
  { id: 'outdoors-v12', name: 'Terrain', url: 'mapbox://styles/mapbox/outdoors-v12' },
] as const;

interface GeocodeFeature {
  id: string;
  place_name: string;
  center: [number, number];
}

interface LocationPickerProps {
  lat?: number;
  lng?: number;
  onLocationChange: (lat: number, lng: number, resolvedAddress?: string) => void;
  onAddressSelect?: (address: string) => void;
  readOnly?: boolean;
  className?: string;
}

export default function LocationPicker({
  lat,
  lng,
  onLocationChange,
  onAddressSelect,
  readOnly = false,
  className = '',
}: LocationPickerProps) {
  const [viewState, setViewState] = useState({
    longitude: lng || DEFAULT_LNG,
    latitude: lat || DEFAULT_LAT,
    zoom: lat && lng ? 15 : 12,
  });
  const [mapStyle, setMapStyle] = useState<string>(MAP_STYLES[1].url);
  const [mapError, setMapError] = useState(false);

  const [searchQuery, setSearchQuery] = useState('');
  const [searchResults, setSearchResults] = useState<GeocodeFeature[]>([]);
  const [searching, setSearching] = useState(false);

  const [showPopup, setShowPopup] = useState(false);
  const [resolvedPlace, setResolvedPlace] = useState<string>('');
  const searchTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

  useEffect(() => {
    if (typeof lat === 'number' && typeof lng === 'number' && lat !== 0 && lng !== 0) {
      setViewState((prev) => ({
        ...prev,
        longitude: lng,
        latitude: lat,
        zoom: prev.zoom < 14 ? 15 : prev.zoom,
      }));
    }
  }, [lat, lng]);

  useEffect(() => {
    return () => {
      if (searchTimerRef.current) clearTimeout(searchTimerRef.current);
    };
  }, []);

  const reverseGeocode = useCallback(async (latitude: number, longitude: number): Promise<string> => {
    if (!MAPBOX_TOKEN) return '';
    try {
      const response = await fetch(
        `https://api.mapbox.com/geocoding/v5/mapbox.places/${longitude},${latitude}.json?access_token=${MAPBOX_TOKEN}&limit=1`,
      );
      if (!response.ok) return '';
      const data = await response.json();
      const placeName = data?.features?.[0]?.place_name || '';
      if (placeName) setResolvedPlace(placeName);
      return placeName;
    } catch {
      return '';
    }
  }, []);

  const handleSearchChange = useCallback((query: string) => {
    setSearchQuery(query);
    if (searchTimerRef.current) clearTimeout(searchTimerRef.current);

    if (!MAPBOX_TOKEN || query.trim().length < 3) {
      setSearchResults([]);
      setSearching(false);
      return;
    }

    setSearching(true);
    searchTimerRef.current = setTimeout(async () => {
      try {
        const response = await fetch(
          `https://api.mapbox.com/geocoding/v5/mapbox.places/${encodeURIComponent(query.trim())}.json?access_token=${MAPBOX_TOKEN}&limit=5&autocomplete=true`,
        );
        if (!response.ok) {
          setSearchResults([]);
          return;
        }
        const data = await response.json();
        setSearchResults(data?.features || []);
      } catch (error) {
        console.error('Geocoding error:', error);
        setSearchResults([]);
      } finally {
        setSearching(false);
      }
    }, 250);
  }, []);

  const handleSelectPlace = useCallback(
    (place: GeocodeFeature) => {
      const [longitude, latitude] = place.center;
      setSearchQuery('');
      setSearchResults([]);
      setResolvedPlace(place.place_name);
      setShowPopup(true);
      setViewState({ longitude, latitude, zoom: 15 });
      onLocationChange(latitude, longitude, place.place_name);
    },
    [onLocationChange],
  );

  const handleMapClick = useCallback(
    async (e: { lngLat: { lng: number; lat: number } }) => {
      if (readOnly) return;
      const { lng: clickedLng, lat: clickedLat } = e.lngLat;
      setResolvedPlace('');
      setShowPopup(true);
      onLocationChange(clickedLat, clickedLng);
      await reverseGeocode(clickedLat, clickedLng);
    },
    [readOnly, onLocationChange, reverseGeocode],
  );

  const handleDetectLocation = useCallback(() => {
    if (navigator.geolocation) {
      navigator.geolocation.getCurrentPosition(
        async (position) => {
          const { latitude, longitude } = position.coords;
          setViewState({ longitude, latitude, zoom: 15 });
          setShowPopup(true);
          const placeName = await reverseGeocode(latitude, longitude);
          onLocationChange(latitude, longitude, placeName || undefined);
        },
        (error) => {
          console.error('Error detecting location:', error);
          onLocationChange(DEFAULT_LAT, DEFAULT_LNG);
          setViewState({ longitude: DEFAULT_LNG, latitude: DEFAULT_LAT, zoom: 12 });
        },
      );
    }
  }, [onLocationChange, reverseGeocode]);

  const handleMapGeolocate = useCallback(
    async (e: { coords: { latitude: number; longitude: number } }) => {
      if (readOnly) return;
      const { latitude, longitude } = e.coords;
      setViewState({ longitude, latitude, zoom: 15 });
      setShowPopup(true);
      const placeName = await reverseGeocode(latitude, longitude);
      onLocationChange(latitude, longitude, placeName || undefined);
    },
    [readOnly, onLocationChange, reverseGeocode],
  );

  return (
    <div className={`space-y-3 ${className}`}>
      <div className="flex items-center justify-between">
        <label className="block text-xs font-semibold text-ink-soft tracking-widest uppercase font-mono">
          Location
        </label>
        {!readOnly && (
          <button
            type="button"
            onClick={handleDetectLocation}
            className="text-xs text-brand-ink hover:underline font-semibold flex items-center gap-1.5 transition-colors cursor-pointer"
          >
            <MapPin className="w-3.5 h-3.5" />
            Detect Location Automatically
          </button>
        )}
      </div>

      {/* Search Bar — mirrors Discovery Map search */}
      {!readOnly && MAPBOX_TOKEN && !mapError && (
        <div className="relative">
          <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-ink-mute pointer-events-none" />
          <input
            type="text"
            value={searchQuery}
            onChange={(e) => handleSearchChange(e.target.value)}
            placeholder="Search street, neighborhood, or landmark..."
            className="w-full pl-10 pr-9 py-3 rounded-xl bg-field border border-field-border hover:border-field-border-hover text-ink placeholder:text-ink-mute focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 transition-all text-sm"
          />
          {searching ? (
            <Loader2 className="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 text-brand-ink animate-spin" />
          ) : searchQuery ? (
            <button
              type="button"
              onClick={() => {
                setSearchQuery('');
                setSearchResults([]);
              }}
              aria-label="Clear location search"
              className="absolute right-3 top-1/2 -translate-y-1/2 text-ink-mute hover:text-ink transition-colors"
            >
              <X className="w-4 h-4" />
            </button>
          ) : null}

          {searchResults.length > 0 && (
            <div className="absolute left-0 right-0 top-full mt-1.5 z-30 bg-panel border border-edge rounded-xl shadow-xl overflow-hidden max-h-60 overflow-y-auto">
              {searchResults.map((place, index) => (
                <button
                  key={place.id || place.place_name}
                  type="button"
                  onClick={() => handleSelectPlace(place)}
                  className={`w-full text-left px-3.5 py-2.5 hover:bg-panel-2 transition-colors flex items-start gap-2.5 ${
                    index !== searchResults.length - 1 ? 'border-b border-edge-soft' : ''
                  }`}
                >
                  <MapPin className="w-4 h-4 text-brand-ink mt-0.5 shrink-0" />
                  <div className="min-w-0 flex-1">
                    <p className="text-sm font-medium text-ink truncate">
                      {place.place_name.split(',')[0]}
                    </p>
                    <p className="text-xs text-ink-soft truncate">{place.place_name}</p>
                  </div>
                </button>
              ))}
            </div>
          )}
        </div>
      )}

      {MAPBOX_TOKEN && !mapError ? (
        <div className="w-full h-80 rounded-2xl overflow-hidden border border-field-border relative shadow-sm bg-panel">
          {/* Map Style Selector — mirrors Discovery Map */}
          <div className="absolute top-3 left-3 z-10 bg-panel/90 backdrop-blur-xl border border-edge rounded-xl p-1 flex flex-wrap gap-1 max-w-[calc(100%-4.5rem)] shadow-md">
            {MAP_STYLES.map((style) => (
              <button
                key={style.id}
                type="button"
                onClick={() => setMapStyle(style.url)}
                className={`px-2.5 py-1 rounded-lg text-[11px] font-medium transition-colors cursor-pointer ${
                  mapStyle === style.url
                    ? 'bg-brand text-on-brand'
                    : 'text-ink-soft hover:bg-panel-2 hover:text-ink'
                }`}
              >
                {style.name}
              </button>
            ))}
          </div>

          <Map
            {...viewState}
            onMove={(evt: ViewStateChangeEvent) => setViewState(evt.viewState)}
            onClick={handleMapClick}
            mapboxAccessToken={MAPBOX_TOKEN}
            mapStyle={mapStyle}
            cursor={readOnly ? 'grab' : 'crosshair'}
            onError={() => setMapError(true)}
            performanceMetricsCollection={false}
          >
            <NavigationControl position="top-right" />
            <FullscreenControl position="top-right" />
            <ScaleControl position="bottom-left" maxWidth={100} unit="metric" />
            {!readOnly && (
              <GeolocateControl
                position="top-right"
                trackUserLocation
                showUserHeading
                onGeolocate={handleMapGeolocate}
              />
            )}

            {typeof lat === 'number' && typeof lng === 'number' && lat !== 0 && lng !== 0 && (
              <Marker
                longitude={lng}
                latitude={lat}
                anchor="bottom"
                onClick={(e) => {
                  e.originalEvent.stopPropagation();
                  setShowPopup((prev) => !prev);
                }}
              >
                <div className="cursor-pointer transition-transform duration-300 hover:scale-110">
                  <div className="relative">
                    <div className="absolute inset-0 bg-brand rounded-full blur-sm opacity-60 animate-pulse" />
                    <div className="w-8 h-8 bg-canvas border-2 border-brand rounded-full flex items-center justify-center shadow-[0_0_15px_rgba(124,28,240,0.6)] relative z-10">
                      <MapPin className="w-4 h-4 text-brand-ink" />
                    </div>
                  </div>
                </div>
              </Marker>
            )}

            {showPopup && typeof lat === 'number' && typeof lng === 'number' && lat !== 0 && lng !== 0 && (
              <Popup
                longitude={lng}
                latitude={lat}
                anchor="bottom"
                offset={40}
                onClose={() => setShowPopup(false)}
                closeButton
                closeOnClick={false}
                maxWidth="280px"
              >
                <div className="p-1.5 text-left space-y-2">
                  <p className="font-semibold text-xs text-gray-900 leading-snug">
                    {resolvedPlace || 'Selected Pin Location'}
                  </p>
                  <p className="text-[11px] font-mono text-gray-500">
                    {lat.toFixed(5)}, {lng.toFixed(5)}
                  </p>
                  {!readOnly && onAddressSelect && resolvedPlace && (
                    <button
                      type="button"
                      onClick={() => {
                        onAddressSelect(resolvedPlace);
                        setShowPopup(false);
                      }}
                      className="w-full bg-gray-900 text-white py-1.5 px-2.5 rounded-lg text-[11px] font-semibold flex items-center justify-center gap-1.5 hover:bg-gray-800 transition-colors cursor-pointer"
                    >
                      <Check className="w-3 h-3" />
                      Use as Street Address
                    </button>
                  )}
                </div>
              </Popup>
            )}
          </Map>

          {!lat && (
            <div className="absolute inset-0 pointer-events-none flex items-center justify-center bg-canvas/35">
              <div className="bg-panel/90 backdrop-blur-md px-4 py-2.5 rounded-xl border border-edge text-ink text-xs sm:text-sm font-medium text-center mx-4">
                Search above, click &ldquo;Detect Location&rdquo;, or tap anywhere on the map
              </div>
            </div>
          )}

          {/* Mapbox popup styling overrides matching Discovery Map */}
          <style
            dangerouslySetInnerHTML={{
              __html: `
                .mapboxgl-popup-content {
                  background: rgba(255, 255, 255, 0.96);
                  backdrop-filter: blur(10px);
                  border-radius: 14px;
                  padding: 10px 12px;
                  box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
                  border: 1px solid rgba(0, 0, 0, 0.08);
                }
                .mapboxgl-popup-tip {
                  border-top-color: rgba(255, 255, 255, 0.96) !important;
                }
                .mapboxgl-popup-close-button {
                  color: #666;
                  font-size: 16px;
                  padding: 4px 8px;
                  border-radius: 0 12px 0 8px;
                }
                .mapboxgl-popup-close-button:hover {
                  background-color: rgba(0, 0, 0, 0.05);
                  color: #000;
                }
              `,
            }}
          />
        </div>
      ) : mapError ? (
        <div className="w-full h-32 rounded-2xl bg-panel border border-field-border flex items-center justify-center text-ink-soft text-sm p-4 text-center">
          <div className="space-y-2">
            <p>Map unavailable due to connection error</p>
            <button
              type="button"
              onClick={() => setMapError(false)}
              className="text-brand-ink hover:underline text-xs font-semibold cursor-pointer"
            >
              Retry
            </button>
          </div>
        </div>
      ) : (
        <div className="w-full h-32 rounded-2xl bg-panel border border-field-border flex items-center justify-center text-ink-mute text-sm">
          Mapbox token not configured
        </div>
      )}

      {typeof lat === 'number' && typeof lng === 'number' && lat !== 0 && lng !== 0 && (
        <div className="text-[11px] text-ink-soft flex items-center gap-1.5 px-1">
          <span className="w-1.5 h-1.5 rounded-full bg-brand animate-pulse" />
          Pinned coordinates: {lat.toFixed(5)}, {lng.toFixed(5)} {!readOnly && '(Click map to adjust)'}
        </div>
      )}
    </div>
  );
}
