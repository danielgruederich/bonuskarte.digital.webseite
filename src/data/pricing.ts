/**
 * Zentrale Preis-Config für bonuskarte.digital.
 *
 * EINZIGE Quelle für Preise, Stufen und das Lifetime-Startangebot.
 * Alle Seiten und Komponenten lesen hieraus — keine hartkodierten Preise mehr.
 *
 * Stand: 2026-12-01 (Daniels Entscheidung)
 */

export type PricingTier = {
  id: string
  name: string
  price: number
  /** Anzeige wie "0 €", "10 €", "49 €" */
  priceLabel: string
  /** z. B. "/ Monat" oder "" für Free */
  period: string
  locations: string
  templates: string
  features: string[]
  ctaLabel: string
  ctaHref: string
  highlight?: boolean
  badge?: string
}

/** Monatsstufen. Reihenfolge = Anzeige-Reihenfolge. */
export const TIERS: PricingTier[] = [
  {
    id: 'free',
    name: 'Free',
    price: 0,
    priceLabel: '0 €',
    period: '',
    locations: '1 Standort',
    templates: '1 Karte',
    features: [
      '1 Standort',
      '1 Karten-Design',
      'Bis 50 Kundenkarten im Umlauf',
      'Einrichtung in 24 h',
      'Apple Wallet & Google Wallet',
    ],
    ctaLabel: 'Kostenlos starten',
    ctaHref: '#lead-form',
  },
  {
    id: 'einstieg',
    name: 'Einstieg',
    price: 10,
    priceLabel: '10 €',
    period: '/ Monat',
    locations: '1 Standort',
    templates: '1 Karte',
    features: [
      '1 Standort',
      '1 Karten-Design',
      'Unbegrenzt Kundenkarten im Umlauf',
      'Push-Nachrichten an Stammkunden',
      'Live-Statistiken (Karten, Stempel)',
      'Scanner-App & Mitarbeiter-Zugänge',
      'Eigenes Branding (Logo, Farbe)',
      'Apple Wallet & Google Wallet',
    ],
    ctaLabel: 'Einstieg wählen',
    ctaHref: '#lead-form',
  },
  {
    id: 'standard',
    name: 'Standard',
    price: 29,
    priceLabel: '29 €',
    period: '/ Monat',
    locations: '1–3 Standorte',
    templates: '10 Karten',
    features: [
      'Alles aus Einstieg',
      'Bis 3 Standorte',
      'Bis 10 Karten-Designs',
      'Empfehlungsprogramm auf der Karte',
      'Geo-Push: Nachricht bei Standort-Nähe',
      'Google-Bewertungen automatisch anfragen',
    ],
    ctaLabel: 'Standard wählen',
    ctaHref: '#lead-form',
    highlight: true,
    badge: 'Meistgewählt',
  },
  {
    id: 'premium',
    name: 'Premium',
    price: 49,
    priceLabel: '49 €',
    period: '/ Monat',
    locations: 'bis 10 Standorte',
    templates: 'Unbegrenzt',
    features: [
      'Alles aus Standard',
      'Bis 10 Standorte',
      'Unbegrenzt Karten-Designs',
      'Automatische Nachrichten (Geburtstag, Inaktivität)',
    ],
    ctaLabel: 'Premium wählen',
    ctaHref: '#lead-form',
  },
]

export const CORPORATE = {
  name: 'Corporate',
  priceLabel: 'Verhandlung',
  locations: 'ab 11 Standorte',
  features: [
    'Alles aus Premium',
    'Ab 11 Standorte',
    'Eigene Domain / White-Label',
    'API-Integration',
    'SLA-Garantie & dedizierter Account Manager',
  ],
  ctaLabel: 'Beratung anfragen',
  ctaHref: 'https://wa.me/491705594140',
}

/** Lifetime-Startangebot — nur bis zum Stichtag. */
export const LIFETIME = {
  deadlineISO: '2026-12-31T23:59:59+01:00',
  deadlineLabel: '31.12.2026',
  intro: 'Einmal zahlen, dauerhaft nutzen.',
  definition:
    'Lifetime umfasst den Umfang der jeweiligen Stufe ohne zeitliche Begrenzung, inklusive Hosting und Updates im Rahmen der bestehenden Funktionen. Neue Funktionen ohne Garantie.',
  tiers: [
    { name: 'Einstieg', price: 250, priceLabel: '250 €' },
    { name: 'Standard', price: 750, priceLabel: '750 €' },
    { name: 'Premium', price: 1500, priceLabel: '1.500 €' },
  ],
} as const

/** Ist das Lifetime-Angebot zum Build-Zeitpunkt noch aktiv? */
export function lifetimeActive(now: Date = new Date()): boolean {
  return now.getTime() <= new Date(LIFETIME.deadlineISO).getTime()
}

/** Preise als Zahlen für Prosa/JSON-LD. */
export const PRICE = {
  free: 0,
  einstieg: 10,
  standard: 29,
  premium: 49,
} as const

/** Häufig gebrauchte Anzeige-Strings. */
export const LABEL = {
  starting: '0 €',
  entry: '10 €',
  standard: '29 €',
  premium: '49 €',
  freeHook: 'Kostenlos starten',
  freeDetail: 'bis 50 Kundenkarten kostenlos',
} as const
