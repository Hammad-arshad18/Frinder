/**
 * Design tokens. Never hardcode a colour or spacing value in a screen — add a token here instead.
 *
 * Direction: "stickers on black". The chrome is monochrome — true black, three tonal greys,
 * white for the thing you should tap next. Colour is saved for people and feelings, and it is
 * always a solid block with ink on top of it: pink for likes, sun for anything special,
 * lilac for second chances, mint for presence. No gradients, no outlines, no tinted greys.
 *
 * Headings, names and numbers are set in Bricolage Grotesque; everything you read at length
 * stays in the platform font.
 */
export const theme = {
  colors: {
    bg: '#000000',
    card: '#141416',
    cardAlt: '#222226',
    elevated: '#2E2E33',
    input: '#1F1F23',
    // Hairline dividers only. Surfaces are separated by tone, not by outlines.
    border: '#26262B',
    borderStrong: '#3D3D44',

    text: '#FFFFFF',
    // 4.5:1+ against bg and card
    muted: '#A6A6B0',
    faint: '#7E7E89',

    /** Text and icons on top of any colour block (pink, sun, lilac, mint, white). */
    ink: '#0A0A0A',

    accent: '#FF5C8A',
    accentSoft: 'rgba(255, 92, 138, 0.16)',

    gold: '#FFD43B',
    goldSoft: 'rgba(255, 212, 59, 0.14)',

    lilac: '#B8A1FF',
    mint: '#4ADE9C',
    sky: '#6FC3FF',

    // Swipe actions. Passing isn't a judgement, so it's neutral rather than red.
    like: '#FF5C8A',
    nope: '#FFFFFF',
    superLike: '#FFD43B',
    rewind: '#B8A1FF',
    online: '#4ADE9C',

    success: '#4ADE9C',
    warning: '#FFD43B',
    danger: '#FF6B6B',
    // Deep enough for white text on top.
    dangerDeep: '#C62828',
    info: '#6FC3FF',

    // The tint a card takes on while you drag it towards a decision.
    washLike: 'rgba(255, 92, 138, 0.38)',
    washPass: 'rgba(0, 0, 0, 0.5)',
    washSuper: 'rgba(255, 212, 59, 0.34)',

    overlay: 'rgba(0, 0, 0, 0.72)',
    scrim: ['transparent', 'rgba(0, 0, 0, 0.45)', 'rgba(0, 0, 0, 0.92)'] as const,
    glass: 'rgba(20, 20, 22, 0.62)',
    glassBorder: 'rgba(255, 255, 255, 0.16)',
    /** Quiet chip on top of a photo. */
    onPhoto: 'rgba(255, 255, 255, 0.18)',
    onPhotoFaint: 'rgba(255, 255, 255, 0.34)',
    white: '#FFFFFF',
    black: '#000000',
  },
  /** Colour blocks for prompts and other content cards, cycled in order. */
  blocks: ['#FF5C8A', '#FFD43B', '#B8A1FF', '#4ADE9C'] as const,
  fonts: {
    display: 'BricolageGrotesque_700Bold',
    displayBold: 'BricolageGrotesque_800ExtraBold',
    displayMedium: 'BricolageGrotesque_500Medium',
  },
  radius: {
    xs: 8,
    sm: 12,
    md: 16,
    lg: 22,
    xl: 32,
    pill: 999,
  },
  font: {
    xs: 12,
    sm: 14,
    md: 16,
    lg: 18,
    xl: 20,
    xxl: 24,
    title: 32,
    hero: 38,
    display: 46,
  },
  space: (n: number) => n * 8,
  motion: {
    fast: 160,
    base: 240,
  },
  shadow: {
    shadowColor: '#000000',
    shadowOpacity: 0.5,
    shadowRadius: 20,
    shadowOffset: { width: 0, height: 10 },
    elevation: 10,
  },
};

/** Text presets for the display face. Spread into a Text style. */
export const display = {
  hero: { fontFamily: theme.fonts.displayBold, fontSize: theme.font.hero, lineHeight: 42, letterSpacing: -1 },
  title: { fontFamily: theme.fonts.displayBold, fontSize: theme.font.title, lineHeight: 36, letterSpacing: -0.8 },
  heading: { fontFamily: theme.fonts.display, fontSize: theme.font.xxl, lineHeight: 28, letterSpacing: -0.4 },
  subheading: { fontFamily: theme.fonts.display, fontSize: theme.font.xl, lineHeight: 24, letterSpacing: -0.2 },
} as const;

/** iOS draws these corners as a squircle; elsewhere it is ignored. */
export const squircle = { borderCurve: 'continuous' } as const;

/** The colour block for the nth content card. */
export function blockColor(index: number): string {
  return theme.blocks[((index % theme.blocks.length) + theme.blocks.length) % theme.blocks.length];
}

export type Theme = typeof theme;
