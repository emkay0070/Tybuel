import type { Metadata } from "next";
import { Space_Grotesk, Plus_Jakarta_Sans, Outfit, Playfair_Display } from "next/font/google";
import "./globals.css";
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
  description: "Beauty & Wellness, Connected. The Beauty & Wellness Business Experience and client booking ecosystem under EOXY STUDIO — Yo.Experience.",
  openGraph: {
    title: "TYBUEL — The Beauty & Wellness Ecosystem",
    description: "Beauty & Wellness, Connected. A New World Is Coming. By EOXY STUDIO — Yo.Experience.",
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
      suppressHydrationWarning
      className={`h-full antialiased ${fontSpaceGrotesk.variable} ${fontJakarta.variable} ${fontOutfit.variable} ${fontPlayfair.variable}`}
    >
      <body className="min-h-full flex flex-col font-sans" suppressHydrationWarning>
        <Providers>{children}</Providers>
      </body>
    </html>
  );
}
