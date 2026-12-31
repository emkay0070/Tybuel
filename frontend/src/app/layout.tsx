import type { Metadata } from "next";
import { Space_Grotesk, Plus_Jakarta_Sans, Outfit, Playfair_Display } from "next/font/google";
import "./globals.css";
import "./expressive-materials.css";
import Providers from "@/components/Providers";

const fontSpaceGrotesk = Space_Grotesk({
  subsets: ["latin"],
  weight: ["400", "500", "600", "700"],
  variable: "--font-space-grotesk",
  display: "swap",
});

const fontJakarta = Plus_Jakarta_Sans({
  subsets: ["latin"],
  variable: "--font-jakarta",
  display: "swap",
});

const fontOutfit = Outfit({
  subsets: ["latin"],
  variable: "--font-outfit",
  display: "swap",
});

const fontPlayfair = Playfair_Display({
  subsets: ["latin"],
  variable: "--font-playfair",
  display: "swap",
});

export const metadata: Metadata = {
  title: "TYBUEL — The Beauty & Wellness Ecosystem",
  description: "Beauty & Wellness, Connected. The Beauty & Wellness Business Experience and client booking ecosystem.",
  openGraph: {
    title: "TYBUEL — The Beauty & Wellness Ecosystem",
    description: "Beauty & Wellness, Connected. Discover experiences, manage your business and connect with the people who make it all possible.",
    siteName: "TYBUEL",
    type: "website",
  },
  twitter: {
    card: "summary_large_image",
    title: "TYBUEL — The Beauty & Wellness Ecosystem",
    description: "Beauty & Wellness, Connected.",
  },
  icons: {
    icon: [
      { url: '/icon.png', type: 'image/png', sizes: '512x512' },
      { url: '/icon.svg', type: 'image/svg+xml' },
      { url: '/favicon.ico', sizes: '48x48' },
    ],
    shortcut: '/favicon.ico',
    apple: '/apple-icon.png',
  },
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html
      lang="en"
      data-theme="noir"
      suppressHydrationWarning
      className={`h-full antialiased ${fontSpaceGrotesk.variable} ${fontJakarta.variable} ${fontOutfit.variable} ${fontPlayfair.variable}`}
    >
      <body className="min-h-full flex flex-col font-sans" suppressHydrationWarning>
        {/*
          Selective optical refraction source. Referenced only by
          .optical-refract::after { backdrop-filter: url(#tybuel-refract) } in
          globals.css, which browsers apply to a masked perimeter band only.
          Kept zero-sized so it never paints or costs layout.
        */}
        <svg
          aria-hidden="true"
          focusable="false"
          width="0"
          height="0"
          style={{ position: 'absolute', width: 0, height: 0, overflow: 'hidden' }}
        >
          <defs>
            <filter
              id="tybuel-refract"
              x="-12%"
              y="-12%"
              width="124%"
              height="124%"
              colorInterpolationFilters="sRGB"
            >
              {/* Smooth low-frequency displacement field (edge refraction). */}
              <feTurbulence
                type="fractalNoise"
                baseFrequency="0.014 0.021"
                numOctaves={1}
                seed={11}
                result="map"
              />
              {/* Restrained chromatic dispersion: each channel displaced by a
                  slightly different magnitude from the same field. */}
              <feColorMatrix
                in="SourceGraphic"
                type="matrix"
                values="1 0 0 0 0  0 0 0 0 0  0 0 0 0 0  0 0 0 1 0"
                result="r"
              />
              <feDisplacementMap in="r" in2="map" scale={5.6} xChannelSelector="R" yChannelSelector="G" result="rd" />
              <feColorMatrix
                in="SourceGraphic"
                type="matrix"
                values="0 0 0 0 0  0 1 0 0 0  0 0 0 0 0  0 0 0 1 0"
                result="g"
              />
              <feDisplacementMap in="g" in2="map" scale={4.4} xChannelSelector="R" yChannelSelector="G" result="gd" />
              <feColorMatrix
                in="SourceGraphic"
                type="matrix"
                values="0 0 0 0 0  0 0 0 0 0  0 0 1 0 0  0 0 0 1 0"
                result="b"
              />
              <feDisplacementMap in="b" in2="map" scale={3.3} xChannelSelector="R" yChannelSelector="G" result="bd" />
              <feComposite in="rd" in2="gd" operator="arithmetic" k1={0} k2={1} k3={1} k4={0} result="rg" />
              <feComposite in="rg" in2="bd" operator="arithmetic" k1={0} k2={1} k3={1} k4={0} />
            </filter>
          </defs>
        </svg>
        <Providers>{children}</Providers>
      </body>
    </html>
  );
}
