import { useRef, useState } from 'react'

type Feld = {
  id: string
  label: string
  kurz: string
  gewicht: number   // visuelle Breite
  quote: number     // von 1000
  stil: 'mega' | 'gewinn' | 'trost' | 'niete'
  schrift: string
  mega?: boolean
}

const FELDER: Feld[] = [
  { id: 'mega',     label: 'Café Flatrate für ein Jahr', kurz: '1 Jahr',  gewicht: 4,  quote: 5,   stil: 'mega',   schrift: '#4A2E04', mega: true },
  { id: 'gewinn-1', label: 'Gewinn 1', kurz: 'Gewinn 1',  gewicht: 84, quote: 180, stil: 'gewinn', schrift: '#FFF6E5' },
  { id: 'trost-1',  label: 'Trostpreis 1', kurz: 'Trost 1',    gewicht: 42, quote: 150, stil: 'trost',  schrift: '#8B1A12' },
  { id: 'gewinn-2', label: 'Gewinn 2', kurz: 'Gewinn 2',    gewicht: 84, quote: 180, stil: 'gewinn', schrift: '#FFF6E5' },
  { id: 'niete',    label: 'Niete', kurz: 'Niete',   gewicht: 20, quote: 155, stil: 'niete',  schrift: '#E8E6E3' },
  { id: 'trost-2',  label: 'Trostpreis 2', kurz: 'Trost 2', gewicht: 42, quote: 150, stil: 'trost',  schrift: '#8B1A12' },
  { id: 'gewinn-3', label: 'Gewinn 3', kurz: 'Gewinn 3',     gewicht: 84, quote: 180, stil: 'gewinn', schrift: '#FFF6E5' },
]

// Farbverläufe wie im Döner-Rad: außen hell, innen dunkel
const VERLAUF: Record<Feld['stil'], [string, string]> = {
  mega:   ['#F6D784', '#B98A28'],
  gewinn: ['#DC4F43', '#8E1A13'],
  trost:  ['#FFFAEE', '#EAD5A8'],
  niete:  ['#5A5450', '#2A2622'],
}

const SUMME_GEWICHT = FELDER.reduce((s, f) => s + f.gewicht, 0)
const MEGA = FELDER[0]
const NAHE_DRAN_GRAD = 10
const JEDER_NTE = 4

function winkelVon(start: number) {
  let w = start
  return FELDER.map(f => {
    const spanne = (f.gewicht / SUMME_GEWICHT) * 360
    const eintrag = { feld: f, von: w, bis: w + spanne, mitte: w + spanne / 2 }
    w += spanne
    return eintrag
  })
}

const SEGMENTE = winkelVon(0)
const MEGA_SEGMENT = SEGMENTE[0]

function ziehen(): Feld {
  const r = Math.random() * 1000
  let summe = 0
  for (const f of FELDER) {
    summe += f.quote
    if (r < summe) return f
  }
  return FELDER[FELDER.length - 1]
}

function polar(cx: number, cy: number, r: number, grad: number) {
  const rad = ((grad - 90) * Math.PI) / 180
  return [cx + r * Math.cos(rad), cy + r * Math.sin(rad)]
}

function pfad(cx: number, cy: number, r: number, von: number, bis: number) {
  const [x1, y1] = polar(cx, cy, r, von)
  const [x2, y2] = polar(cx, cy, r, bis)
  const gross = bis - von > 180 ? 1 : 0
  return `M ${cx} ${cy} L ${x1} ${y1} A ${r} ${r} 0 ${gross} 1 ${x2} ${y2} Z`
}

const LEDS = Array.from({ length: 32 }, (_, i) => (i * 360) / 32)

export default function BewertungsRad() {
  const [drehung, setDrehung] = useState(0)
  const [laeuft, setLaeuft] = useState(false)
  const [ergebnis, setErgebnis] = useState<Feld | null>(null)
  const zaehler = useRef(0)

  function drehen() {
    if (laeuft) return
    setLaeuft(true)
    setErgebnis(null)

    const feld = ziehen()
    zaehler.current += 1

    let ziel: number
    if (feld.mega) {
      ziel = MEGA_SEGMENT.mitte
    } else if (zaehler.current % JEDER_NTE === 0) {
      ziel = MEGA_SEGMENT.von - NAHE_DRAN_GRAD
    } else {
      const s = SEGMENTE.find(x => x.feld.id === feld.id)!
      ziel = s.mitte + (Math.random() * (s.bis - s.von) * 0.6 - (s.bis - s.von) * 0.3)
    }

    const start = drehung % 360
    const zielWinkel = start + 360 * 7 + ((360 - ziel) - start + 360) % 360
    const dauer = feld.mega ? 6200 : 4800
    const beginn = performance.now()

    function schritt(jetzt: number) {
      const t = Math.min((jetzt - beginn) / dauer, 1)
      const e = 1 - Math.pow(1 - t, 5)
      setDrehung(start + (zielWinkel - start) * e)
      if (t < 1) requestAnimationFrame(schritt)
      else {
        setLaeuft(false)
        setErgebnis(feld)
      }
    }
    requestAnimationFrame(schritt)
  }

  const cx = 200
  const cy = 200
  const r = 168

  return (
    <div className="flex flex-col items-center">
      <div
        className="relative w-full max-w-[440px]"
        style={{ background: 'radial-gradient(circle at 50% 45%, rgba(255,205,90,0.22) 0%, rgba(255,160,60,0.08) 38%, transparent 62%)' }}
      >
        <svg viewBox="0 0 400 400" className="w-full h-auto">
          <defs>
            {(Object.keys(VERLAUF) as Feld['stil'][]).map(stil => (
              <radialGradient key={stil} id={`grad-${stil}`} cx="50%" cy="50%" r="50%">
                <stop offset="55%" stopColor={VERLAUF[stil][1]} />
                <stop offset="100%" stopColor={VERLAUF[stil][0]} />
              </radialGradient>
            ))}
            <linearGradient id="gold-ring" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor="#FFF0B8" />
              <stop offset="50%" stopColor="#E5BC4F" />
              <stop offset="100%" stopColor="#8F6A1C" />
            </linearGradient>
          </defs>

          {/* Goldring */}
          <circle cx={cx} cy={cy} r={r + 20} fill="url(#gold-ring)" />
          <circle cx={cx} cy={cy} r={r + 12} fill="#1A1410" />

          {/* LEDs */}
          {LEDS.map((grad, i) => {
            const [x, y] = polar(cx, cy, r + 16, grad)
            return <circle key={i} cx={x} cy={y} r="2.6" fill={i % 2 ? '#FFF0B8' : '#E5BC4F'} opacity="0.9" />
          })}

          {/* Rad */}
          <g style={{ transform: `rotate(${drehung}deg)`, transformOrigin: '200px 200px' }}>
            {SEGMENTE.map(s => (
              <g key={s.feld.id}>
                <path d={pfad(cx, cy, r, s.von, s.bis)} fill={`url(#grad-${s.feld.stil})`} stroke="#1A1410" strokeWidth="1" />
                {!s.feld.mega && s.bis - s.von > 18 && (
                  <text
                    x={polar(cx, cy, r * 0.66, s.mitte)[0]}
                    y={polar(cx, cy, r * 0.66, s.mitte)[1]}
                    fill={s.feld.schrift}
                    fontSize="13"
                    fontWeight="700"
                    textAnchor="middle"
                    dominantBaseline="middle"
                    transform={`rotate(${s.mitte} ${polar(cx, cy, r * 0.66, s.mitte)[0]} ${polar(cx, cy, r * 0.66, s.mitte)[1]})`}
                  >
                    {s.feld.kurz}
                  </text>
                )}
              </g>
            ))}
            <circle cx={cx} cy={cy} r="34" fill="url(#gold-ring)" stroke="#8F6A1C" strokeWidth="1.5" />
            <text x={cx} y={cy} fill="#2a1500" fontSize="13" fontWeight="800" textAnchor="middle" dominantBaseline="middle">
              DREH
            </text>
          </g>

          {/* Zeiger */}
          <polygon points="200,2 188,32 212,32" fill="url(#gold-ring)" stroke="#8F6A1C" strokeWidth="1" />
        </svg>

        <div className="absolute left-1/2 -translate-x-1/2 -bottom-2 text-center">
          <span className="inline-block bg-amber text-ink text-[11px] font-bold tracking-[0.15em] uppercase px-2 py-1">
            Café Flatrate · 1 Jahr · 5 von 1000
          </span>
        </div>
      </div>

      <button
        onClick={drehen}
        disabled={laeuft}
        className="mt-10 px-10 py-4 text-base font-bold tracking-wide transition-transform active:scale-95 disabled:opacity-40"
        style={{
          background: laeuft ? '#3a3a3a' : 'linear-gradient(135deg, #E5BC4F 0%, #FFF0B8 50%, #B98A28 100%)',
          color: laeuft ? '#9a9a9a' : '#2a1500',
          boxShadow: laeuft ? 'none' : '0 8px 24px rgba(229,188,79,0.35)',
        }}
      >
        {laeuft ? 'Dreht …' : 'Drehen!'}
      </button>

      <div className="h-28 mt-6 text-center" aria-live="polite">
        {ergebnis && (
          <div>
            <div className="text-ink/40 text-xs tracking-[0.3em] uppercase mb-1">
              {ergebnis.mega ? 'Hauptgewinn' : ergebnis.id === 'niete' ? 'Diesmal nicht' : 'Dein Gewinn'}
            </div>
            <div className={`text-2xl font-bold ${ergebnis.mega ? 'text-amber-text' : 'text-ink'}`}>
              {ergebnis.label}
            </div>
            <div className="text-ink/40 text-xs mt-2">
              So landet der Gewinn als Gutschein in Apple Wallet und wird beim Einlösen zur Stempelkarte.
            </div>
          </div>
        )}
      </div>

      <p className="text-ink/30 text-[11px] text-center max-w-sm">
        Beispielrad mit festen Quoten. Die Quoten deines Rads legst du selbst fest, auf 1000 Drehungen gerechnet.
      </p>
    </div>
  )
}
