import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import React, { forwardRef, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  type StyleProp,
  StyleSheet,
  Switch,
  Text,
  TextInput,
  type TextInputInstance,
  type TextInputProps,
  View,
  type ViewStyle,
} from 'react-native';
import { haptic } from '../lib/haptics';
import { display, squircle, theme } from '../theme';

type IconName = React.ComponentProps<typeof Ionicons>['name'];

// ------------------------------------------------------------------ Button

type ButtonProps = {
  label: string;
  onPress: () => void;
  loading?: boolean;
  disabled?: boolean;
  /** primary is white (the next step); accent is pink (a like or a message); ink is for use on a colour block. */
  variant?: 'primary' | 'accent' | 'ink' | 'secondary' | 'outline' | 'ghost' | 'danger';
  icon?: IconName;
  size?: 'md' | 'sm';
  style?: StyleProp<ViewStyle>;
  accessibilityHint?: string;
};

export function Button({
  label,
  onPress,
  loading,
  disabled,
  variant = 'primary',
  icon,
  size = 'md',
  style,
  accessibilityHint,
}: ButtonProps) {
  const isDisabled = disabled || loading;
  const textColor =
    variant === 'primary' || variant === 'accent' || variant === 'danger' ? theme.colors.ink : theme.colors.text;

  const content = loading ? (
    <ActivityIndicator color={textColor} />
  ) : (
    <View style={styles.buttonInner}>
      {icon ? <Ionicons name={icon} size={size === 'sm' ? 16 : 19} color={textColor} /> : null}
      <Text style={[styles.buttonLabel, size === 'sm' && styles.buttonLabelSm, { color: textColor }]}>{label}</Text>
    </View>
  );

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityHint={accessibilityHint}
      accessibilityState={{ disabled: !!isDisabled, busy: !!loading }}
      onPress={() => {
        haptic.tap();
        onPress();
      }}
      disabled={isDisabled}
      style={({ pressed }) => [
        styles.button,
        size === 'sm' && styles.buttonSm,
        variant === 'accent' && styles.buttonAccent,
        variant === 'ink' && styles.buttonInk,
        variant === 'secondary' && styles.buttonSecondary,
        variant === 'outline' && styles.buttonOutline,
        variant === 'ghost' && styles.buttonGhost,
        variant === 'danger' && styles.buttonDanger,
        pressed && !isDisabled && styles.pressed,
        isDisabled && styles.disabled,
        style,
      ]}
    >
      {content}
    </Pressable>
  );
}

// ------------------------------------------------------------------ IconButton

type IconButtonProps = {
  icon: IconName;
  onPress: () => void;
  label: string;
  size?: number;
  color?: string;
  background?: string;
  disabled?: boolean;
  badge?: number;
  style?: StyleProp<ViewStyle>;
};

export function IconButton({
  icon,
  onPress,
  label,
  size = 44,
  color = theme.colors.text,
  background = theme.colors.cardAlt,
  disabled,
  badge,
  style,
}: IconButtonProps) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      hitSlop={8}
      disabled={disabled}
      onPress={() => {
        haptic.tap();
        onPress();
      }}
      style={({ pressed }) => [
        styles.iconButton,
        { width: size, height: size, borderRadius: size / 2, backgroundColor: background },
        pressed && styles.pressed,
        disabled && styles.disabled,
        style,
      ]}
    >
      <Ionicons name={icon} size={Math.round(size * 0.48)} color={color} />
      {badge ? <Badge count={badge} style={styles.iconBadge} /> : null}
    </Pressable>
  );
}

// ------------------------------------------------------------------ Badge

export function Badge({ count, style }: { count: number; style?: StyleProp<ViewStyle> }) {
  if (count <= 0) return null;
  return (
    <View style={[styles.badge, style]} accessibilityLabel={`${count} unread`}>
      <Text style={styles.badgeText}>{count > 99 ? '99+' : count}</Text>
    </View>
  );
}

// ------------------------------------------------------------------ TextField

type TextFieldProps = TextInputProps & {
  label?: string;
  error?: string;
  hint?: string;
  icon?: IconName;
  maxCount?: number;
};

export const TextField = forwardRef<TextInputInstance, TextFieldProps>(function TextField(
  { label, error, hint, icon, maxCount, style, secureTextEntry, value, ...props },
  ref,
) {
  const [focused, setFocused] = useState(false);
  const [revealed, setRevealed] = useState(false);
  const isSecret = !!secureTextEntry;

  return (
    <View style={styles.field}>
      {label ? (
        <View style={styles.fieldLabelRow}>
          <Text style={styles.fieldLabel}>{label}</Text>
          {maxCount ? (
            <Text style={[styles.fieldCounter, (value?.length ?? 0) > maxCount && styles.fieldCounterOver]}>
              {value?.length ?? 0}/{maxCount}
            </Text>
          ) : null}
        </View>
      ) : null}
      <View
        style={[
          styles.inputWrap,
          focused && styles.inputFocused,
          error ? styles.inputError : null,
        ]}
      >
        {icon ? <Ionicons name={icon} size={19} color={focused ? theme.colors.text : theme.colors.faint} style={styles.inputIcon} /> : null}
        <TextInput
          ref={ref}
          accessibilityLabel={label ?? props.placeholder}
          autoCapitalize="none"
          keyboardAppearance="dark"
          {...props}
          placeholderTextColor={theme.colors.faint}
          style={[styles.input, style]}
          selectionColor={theme.colors.accent}
          secureTextEntry={isSecret && !revealed}
          value={value}
          onFocus={(e) => {
            setFocused(true);
            props.onFocus?.(e);
          }}
          onBlur={(e) => {
            setFocused(false);
            props.onBlur?.(e);
          }}
        />
        {isSecret ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={revealed ? 'Hide password' : 'Show password'}
            hitSlop={10}
            onPress={() => setRevealed((v) => !v)}
            style={styles.inputTrailing}
          >
            <Ionicons name={revealed ? 'eye-off-outline' : 'eye-outline'} size={20} color={theme.colors.muted} />
          </Pressable>
        ) : null}
      </View>
      {error ? (
        <Text style={styles.fieldError} accessibilityLiveRegion="polite">
          {error}
        </Text>
      ) : hint ? (
        <Text style={styles.fieldHint}>{hint}</Text>
      ) : null}
    </View>
  );
});

// ------------------------------------------------------------------ Chips

type ChipProps = { label: string; selected: boolean; onPress: () => void; icon?: IconName; disabled?: boolean };

export function Chip({ label, selected, onPress, icon, disabled }: ChipProps) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ selected, disabled }}
      disabled={disabled}
      onPress={() => {
        haptic.tap();
        onPress();
      }}
      style={({ pressed }) => [
        styles.chip,
        selected && styles.chipSelected,
        pressed && styles.pressed,
        disabled && !selected && styles.disabled,
      ]}
    >
      {icon ? (
        <Ionicons name={icon} size={16} color={selected ? theme.colors.ink : theme.colors.muted} />
      ) : null}
      <Text style={[styles.chipLabel, selected && styles.chipLabelSelected]}>{label}</Text>
    </Pressable>
  );
}

export function ChipRow<T extends string | number>({
  options,
  value,
  onChange,
}: {
  options: { value: T; label: string; icon?: IconName }[];
  value: T | null;
  onChange: (value: T) => void;
}) {
  return (
    <View style={styles.chipRow}>
      {options.map((option) => (
        <Chip
          key={String(option.value)}
          label={option.label}
          icon={option.icon}
          selected={value === option.value}
          onPress={() => onChange(option.value)}
        />
      ))}
    </View>
  );
}

/** Read-only tag, e.g. interests on a profile card. */
export function Tag({ label, highlighted, light }: { label: string; highlighted?: boolean; light?: boolean }) {
  return (
    <View style={[styles.tag, highlighted && styles.tagHighlighted, light && styles.tagLight]}>
      <Text style={[styles.tagText, highlighted && styles.tagTextHighlighted]}>{label}</Text>
    </View>
  );
}

// ------------------------------------------------------------------ Avatar

export function Avatar({
  uri,
  name,
  size = 56,
  ring,
  online,
}: {
  uri?: string | null;
  name?: string;
  size?: number;
  ring?: boolean;
  online?: boolean;
}) {
  const dimension = { width: size, height: size, borderRadius: size / 2 };
  const inner = uri ? (
    <Image source={{ uri }} style={dimension} contentFit="cover" transition={200} accessibilityIgnoresInvertColors />
  ) : (
    <View style={[styles.avatarFallback, dimension]}>
      <Text style={[styles.avatarFallbackText, { fontSize: size * 0.38 }]}>{name?.charAt(0).toUpperCase() ?? '?'}</Text>
    </View>
  );

  return (
    <View accessibilityLabel={name ? `${name}'s photo` : undefined}>
      {ring ? (
        <View style={[styles.avatarRing, { width: size + 10, height: size + 10, borderRadius: (size + 10) / 2 }]}>{inner}</View>
      ) : (
        inner
      )}
      {online ? <View style={[styles.onlineDot, { right: ring ? 3 : 0, bottom: ring ? 3 : 0 }]} /> : null}
    </View>
  );
}

// ------------------------------------------------------------------ Layout helpers

export function Card({ children, style }: { children: React.ReactNode; style?: StyleProp<ViewStyle> }) {
  return <View style={[styles.card, style]}>{children}</View>;
}

export function SectionTitle({ children, action }: { children: string; action?: React.ReactNode }) {
  return (
    <View style={styles.sectionTitleRow}>
      <Text style={styles.sectionTitle} accessibilityRole="header">
        {children}
      </Text>
      {action}
    </View>
  );
}

type ListRowProps = {
  icon?: IconName;
  iconColor?: string;
  label: string;
  value?: string;
  onPress?: () => void;
  destructive?: boolean;
  right?: React.ReactNode;
  last?: boolean;
  /** The row's action is running: shows a spinner and ignores taps until it is done. */
  busy?: boolean;
};

export function ListRow({ icon, iconColor, label, value, onPress, destructive, right, last, busy }: ListRowProps) {
  const color = destructive ? theme.colors.danger : theme.colors.text;

  return (
    <Pressable
      accessibilityRole={onPress ? 'button' : undefined}
      accessibilityState={{ busy: !!busy, disabled: !onPress || !!busy }}
      onPress={onPress}
      disabled={!onPress || busy}
      style={({ pressed }) => [styles.listRow, !last && styles.listRowDivider, pressed && onPress && styles.listRowPressed]}
    >
      {icon ? <RowIcon icon={icon} color={destructive ? theme.colors.danger : iconColor} /> : null}
      <Text style={[styles.listRowLabel, { color }]} numberOfLines={1}>
        {label}
      </Text>
      {value ? (
        <Text style={styles.listRowValue} numberOfLines={1}>
          {value}
        </Text>
      ) : null}
      {busy ? (
        <ActivityIndicator size="small" color={theme.colors.muted} />
      ) : (
        (right ?? (onPress ? <Ionicons name="chevron-forward" size={18} color={theme.colors.faint} /> : null))
      )}
    </Pressable>
  );
}

/** Icon tile for list rows: neutral by default, a solid colour block when the row deserves one. */
function RowIcon({ icon, color }: { icon: IconName; color?: string }) {
  return (
    <View style={[styles.listRowIcon, color ? { backgroundColor: color } : null]}>
      <Ionicons name={icon} size={18} color={color ? theme.colors.ink : theme.colors.text} />
    </View>
  );
}

export function ToggleRow({
  icon,
  iconColor,
  label,
  description,
  value,
  onChange,
  disabled,
  last,
}: {
  icon?: IconName;
  /** Solid colour block behind the icon, like ListRow. */
  iconColor?: string;
  disabled?: boolean;
  label: string;
  description?: string;
  value: boolean;
  /** May return a promise: the switch flips at once and shows a spinner until it settles. */
  onChange: (value: boolean) => void | Promise<unknown>;
  last?: boolean;
}) {
  // The value the person just chose, shown while the save is on its way. If the save fails
  // the caller reports it and the switch falls back to `value`.
  const [pending, setPending] = useState<boolean | null>(null);

  return (
    <View style={[styles.listRow, !last && styles.listRowDivider]}>
      {icon ? <RowIcon icon={icon} color={iconColor} /> : null}
      <View style={styles.flex}>
        <Text style={styles.listRowLabel}>{label}</Text>
        {description ? <Text style={styles.listRowDescription}>{description}</Text> : null}
      </View>
      {pending !== null ? <ActivityIndicator size="small" color={theme.colors.muted} /> : null}
      <Switch
        value={pending ?? value}
        disabled={disabled || pending !== null}
        onValueChange={(v) => {
          haptic.tap();
          const result = onChange(v);
          if (result && typeof result.then === 'function') {
            setPending(v);
            result.then(
              () => setPending(null),
              () => setPending(null),
            );
          }
        }}
        trackColor={{ true: theme.colors.accent, false: theme.colors.elevated }}
        thumbColor={theme.colors.white}
        ios_backgroundColor={theme.colors.elevated}
        accessibilityLabel={label}
      />
    </View>
  );
}

/** − value + control for numbers like age or distance. */
export function Stepper({
  label,
  value: saved,
  onChange,
  min,
  max,
  step = 1,
  format = (v) => String(v),
}: {
  label: string;
  value: number;
  /** May return a promise: the new number shows at once and the buttons wait until it settles. */
  onChange: (value: number) => void | Promise<unknown>;
  min: number;
  max: number;
  step?: number;
  format?: (value: number) => string;
}) {
  const [pending, setPending] = useState<number | null>(null);
  const saving = pending !== null;
  const value = pending ?? saved;

  const change = (delta: number) => {
    if (saving) return;
    const next = Math.min(max, Math.max(min, value + delta));
    if (next !== value) {
      haptic.tap();
      const result = onChange(next);
      if (result && typeof result.then === 'function') {
        setPending(next);
        result.then(
          () => setPending(null),
          () => setPending(null),
        );
      }
    }
  };

  return (
    <View style={styles.stepper} accessibilityRole="adjustable" accessibilityLabel={label} accessibilityValue={{ text: format(value) }}>
      <Text style={styles.stepperLabel}>{label}</Text>
      <View style={styles.stepperControls}>
        <Pressable accessibilityLabel={`Decrease ${label}`} onPress={() => change(-step)} disabled={value <= min || saving} style={[styles.stepperButton, (value <= min || saving) && styles.disabled]}>
          <Ionicons name="remove" size={18} color={theme.colors.text} />
        </Pressable>
        <Text style={styles.stepperValue}>{format(value)}</Text>
        <Pressable accessibilityLabel={`Increase ${label}`} onPress={() => change(step)} disabled={value >= max || saving} style={[styles.stepperButton, (value >= max || saving) && styles.disabled]}>
          <Ionicons name="add" size={18} color={theme.colors.text} />
        </Pressable>
      </View>
    </View>
  );
}

export function ProgressBar({ value, color = theme.colors.accent }: { value: number; color?: string }) {
  return (
    <View style={styles.progressTrack} accessibilityRole="progressbar" accessibilityValue={{ min: 0, max: 100, now: value }}>
      <View style={[styles.progressFill, { width: `${Math.max(0, Math.min(100, value))}%`, backgroundColor: color }]} />
    </View>
  );
}

// ------------------------------------------------------------------ States

export function EmptyState({
  icon,
  title,
  message,
  action,
  color = theme.colors.accent,
}: {
  icon: IconName;
  title: string;
  message: string;
  action?: React.ReactNode;
  /** Colour of the sticker behind the icon. */
  color?: string;
}) {
  return (
    <View style={styles.empty}>
      <View style={[styles.emptyIcon, { backgroundColor: color }]}>
        <Ionicons name={icon} size={38} color={theme.colors.ink} />
      </View>
      <Text style={styles.emptyTitle}>{title}</Text>
      <Text style={styles.emptyText}>{message}</Text>
      {action ? <View style={styles.emptyAction}>{action}</View> : null}
    </View>
  );
}

export function ErrorState({ message, onRetry }: { message: string; onRetry: () => void }) {
  return (
    <EmptyState
      icon="cloud-offline"
      color={theme.colors.lilac}
      title="Something went wrong"
      message={message}
      action={<Button label="Try again" icon="refresh" variant="secondary" onPress={onRetry} />}
    />
  );
}

export function Loading({ label }: { label?: string }) {
  return (
    <View style={styles.loading}>
      <ActivityIndicator color={theme.colors.accent} size="large" />
      {label ? <Text style={styles.loadingText}>{label}</Text> : null}
    </View>
  );
}

export function Banner({
  tone = 'info',
  icon,
  text,
  action,
}: {
  tone?: 'info' | 'warning' | 'danger' | 'success';
  icon?: IconName;
  text: string;
  action?: { label: string; onPress: () => void; busy?: boolean };
}) {
  const color = {
    info: theme.colors.info,
    warning: theme.colors.warning,
    danger: theme.colors.danger,
    success: theme.colors.success,
  }[tone];

  return (
    <View style={[styles.banner, { backgroundColor: `${color}1F` }]}>
      <Ionicons name={icon ?? 'information-circle-outline'} size={20} color={color} />
      <Text style={styles.bannerText}>{text}</Text>
      {action?.busy ? (
        <ActivityIndicator size="small" color={color} />
      ) : action ? (
        <Text style={[styles.bannerAction, { color }]} onPress={action.onPress} accessibilityRole="button" suppressHighlighting>
          {action.label}
        </Text>
      ) : null}
    </View>
  );
}

export function Checkbox({ checked, onChange, children }: { checked: boolean; onChange: (v: boolean) => void; children: React.ReactNode }) {
  return (
    <Pressable
      accessibilityRole="checkbox"
      accessibilityState={{ checked }}
      onPress={() => {
        haptic.tap();
        onChange(!checked);
      }}
      style={styles.checkboxRow}
    >
      <View style={[styles.checkbox, checked && styles.checkboxChecked]}>
        {checked ? <Ionicons name="checkmark" size={17} color={theme.colors.ink} /> : null}
      </View>
      <View style={styles.flex}>{children}</View>
    </Pressable>
  );
}

// ------------------------------------------------------------------ styles

export const styles = StyleSheet.create({
  flex: { flex: 1 },
  pressed: { opacity: 0.88, transform: [{ scale: 0.97 }] },
  disabled: { opacity: 0.38 },

  button: {
    height: 56,
    borderRadius: theme.radius.pill,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: theme.space(3),
    backgroundColor: theme.colors.white,
  },
  buttonSm: { height: 42, paddingHorizontal: theme.space(2.25) },
  buttonAccent: { backgroundColor: theme.colors.accent },
  buttonInk: { backgroundColor: theme.colors.ink },
  buttonSecondary: { backgroundColor: theme.colors.cardAlt },
  buttonOutline: { backgroundColor: 'transparent', borderWidth: 1.5, borderColor: theme.colors.borderStrong },
  buttonGhost: { backgroundColor: 'transparent' },
  buttonDanger: { backgroundColor: theme.colors.danger },
  buttonInner: { flexDirection: 'row', alignItems: 'center', gap: theme.space(1) },
  buttonLabel: { fontSize: 17, fontWeight: '700', letterSpacing: -0.2 },
  buttonLabelSm: { fontSize: 15 },

  iconButton: { alignItems: 'center', justifyContent: 'center' },
  iconBadge: { position: 'absolute', top: -3, right: -3 },

  badge: {
    minWidth: 20,
    height: 20,
    paddingHorizontal: 6,
    borderRadius: 10,
    backgroundColor: theme.colors.accent,
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: 2,
    borderColor: theme.colors.bg,
  },
  badgeText: { color: theme.colors.ink, fontSize: 11, fontWeight: '800' },

  field: { marginBottom: theme.space(2) },
  fieldLabelRow: { flexDirection: 'row', justifyContent: 'space-between', marginBottom: theme.space(1), paddingHorizontal: 4 },
  fieldLabel: { color: theme.colors.muted, fontSize: theme.font.sm, fontWeight: '600' },
  fieldCounter: { color: theme.colors.faint, fontSize: theme.font.xs, fontVariant: ['tabular-nums'] },
  fieldCounterOver: { color: theme.colors.danger },
  inputWrap: {
    flexDirection: 'row',
    alignItems: 'center',
    backgroundColor: theme.colors.input,
    // Always present so focus doesn't shift the layout.
    borderWidth: 1.5,
    borderColor: 'transparent',
    borderRadius: theme.radius.md,
    paddingHorizontal: theme.space(2),
    ...squircle,
  },
  inputFocused: { borderColor: theme.colors.text, backgroundColor: theme.colors.card },
  inputError: { borderColor: theme.colors.danger },
  inputIcon: { marginRight: theme.space(1.25) },
  input: {
    flex: 1,
    paddingVertical: theme.space(2),
    color: theme.colors.text,
    fontSize: 17,
  },
  inputTrailing: { paddingLeft: theme.space(1) },
  fieldError: { color: theme.colors.danger, fontSize: theme.font.xs, marginTop: 6, paddingHorizontal: 4 },
  fieldHint: { color: theme.colors.faint, fontSize: theme.font.xs, marginTop: 6, paddingHorizontal: 4, lineHeight: 17 },

  chipRow: { flexDirection: 'row', flexWrap: 'wrap', gap: theme.space(1) },
  chip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    minHeight: 42,
    paddingHorizontal: theme.space(2),
    borderRadius: theme.radius.pill,
    backgroundColor: theme.colors.cardAlt,
  },
  chipSelected: { backgroundColor: theme.colors.white },
  chipLabel: { color: theme.colors.text, fontSize: 15, fontWeight: '600' },
  chipLabelSelected: { color: theme.colors.ink },

  tag: {
    paddingHorizontal: theme.space(1.5),
    paddingVertical: 7,
    borderRadius: theme.radius.pill,
    backgroundColor: theme.colors.cardAlt,
  },
  tagLight: { backgroundColor: theme.colors.onPhoto },
  tagHighlighted: { backgroundColor: theme.colors.accent },
  tagText: { color: theme.colors.text, fontSize: theme.font.sm, fontWeight: '600' },
  tagTextHighlighted: { color: theme.colors.ink },

  avatarFallback: { backgroundColor: theme.colors.elevated, alignItems: 'center', justifyContent: 'center' },
  avatarFallbackText: { color: theme.colors.text, fontFamily: theme.fonts.display },
  avatarRing: { alignItems: 'center', justifyContent: 'center', borderWidth: 2.5, borderColor: theme.colors.accent },
  onlineDot: {
    position: 'absolute',
    width: 15,
    height: 15,
    borderRadius: 8,
    backgroundColor: theme.colors.online,
    borderWidth: 3,
    borderColor: theme.colors.bg,
  },

  card: {
    backgroundColor: theme.colors.card,
    borderRadius: theme.radius.lg,
    padding: theme.space(2.25),
    ...squircle,
  },
  sectionTitleRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    marginBottom: theme.space(1.25),
    marginTop: theme.space(1.5),
    paddingHorizontal: 4,
  },
  sectionTitle: { color: theme.colors.text, ...display.subheading },

  listRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.5),
    paddingVertical: theme.space(1.5),
    minHeight: 58,
  },
  listRowDivider: { borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: theme.colors.border },
  listRowPressed: { opacity: 0.6 },
  listRowIcon: {
    width: 34,
    height: 34,
    borderRadius: 11,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.elevated,
    ...squircle,
  },
  listRowLabel: { flex: 1, color: theme.colors.text, fontSize: theme.font.md, fontWeight: '500' },
  listRowValue: { color: theme.colors.muted, fontSize: 15, maxWidth: '45%' },
  listRowDescription: { color: theme.colors.muted, fontSize: 13, marginTop: 2, lineHeight: 18 },

  stepper: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingVertical: theme.space(1) },
  stepperLabel: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '500' },
  stepperControls: { flexDirection: 'row', alignItems: 'center', gap: theme.space(1) },
  stepperButton: {
    width: 40,
    height: 40,
    borderRadius: 20,
    backgroundColor: theme.colors.elevated,
    alignItems: 'center',
    justifyContent: 'center',
  },
  stepperValue: {
    color: theme.colors.text,
    fontFamily: theme.fonts.display,
    fontSize: theme.font.lg,
    minWidth: 68,
    textAlign: 'center',
    fontVariant: ['tabular-nums'],
  },

  progressTrack: { height: 8, borderRadius: 4, backgroundColor: theme.colors.elevated, overflow: 'hidden' },
  progressFill: { height: '100%', borderRadius: 4 },

  empty: { alignItems: 'center', paddingHorizontal: theme.space(4), gap: theme.space(1) },
  emptyIcon: {
    width: 92,
    height: 92,
    borderRadius: 30,
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: theme.space(2),
    transform: [{ rotate: '-6deg' }],
    ...squircle,
  },
  emptyTitle: { color: theme.colors.text, ...display.heading, textAlign: 'center' },
  emptyText: { color: theme.colors.muted, textAlign: 'center', lineHeight: 23, fontSize: theme.font.md },
  emptyAction: { marginTop: theme.space(2), alignSelf: 'stretch' },

  loading: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: theme.space(1.5) },
  loadingText: { color: theme.colors.muted },

  banner: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.25),
    paddingVertical: theme.space(1.5),
    paddingHorizontal: theme.space(1.75),
    borderRadius: theme.radius.md,
    ...squircle,
  },
  bannerText: { flex: 1, color: theme.colors.text, fontSize: theme.font.sm, lineHeight: 20 },
  bannerAction: { fontWeight: '700', fontSize: theme.font.sm },

  checkboxRow: { flexDirection: 'row', alignItems: 'flex-start', gap: theme.space(1.5), paddingVertical: theme.space(0.75) },
  checkbox: {
    width: 26,
    height: 26,
    borderRadius: 9,
    borderWidth: 1.5,
    borderColor: theme.colors.borderStrong,
    alignItems: 'center',
    justifyContent: 'center',
    ...squircle,
  },
  checkboxChecked: { backgroundColor: theme.colors.white, borderColor: theme.colors.white },
});
