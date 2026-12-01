import { Ionicons } from '@expo/vector-icons';
import React, { useState } from 'react';
import { ActivityIndicator, Alert, Pressable, StyleSheet, Text, View } from 'react-native';
import { endpoints } from '../api/endpoints';
import { REPORT_REASONS, type ReportReason } from '../api/types';
import { errorMessage } from '../utils/errors';
import { theme } from '../theme';
import { Sheet } from './Sheet';
import { useToast } from './Toast';
import { Button, TextField } from './ui';

type Target = { id: number; name: string };

export type SafetyOutcome = 'reported' | 'blocked' | 'unmatched';

/**
 * One entry point for every safety action on another person: report (anonymous, also blocks),
 * block, and — inside a match — unmatch. Reachable within two taps from cards, profiles and chats.
 */
export function SafetySheet({
  target,
  visible,
  onClose,
  onDone,
  matchId,
  messageId,
}: {
  target: Target | null;
  visible: boolean;
  onClose: () => void;
  onDone: (outcome: SafetyOutcome) => void;
  matchId?: number | null;
  messageId?: number;
}) {
  const toast = useToast();
  const [step, setStep] = useState<'menu' | 'reason' | 'details'>('menu');
  const [reason, setReason] = useState<ReportReason | null>(null);
  const [details, setDetails] = useState('');
  /** Which request is running; the rest of the sheet waits for it. */
  const [busy, setBusy] = useState<false | 'report' | 'block' | 'unmatch'>(false);

  const reset = () => {
    setStep('menu');
    setReason(null);
    setDetails('');
    setBusy(false);
  };

  const close = () => {
    reset();
    onClose();
  };

  if (!target) return null;

  const submitReport = async () => {
    if (!reason || busy) return;
    setBusy('report');
    try {
      const { message } = await endpoints.report({
        user_id: target.id,
        reason,
        details: details.trim() || undefined,
        message_id: messageId,
      });
      toast.show(message, 'success');
      reset();
      onDone('reported');
    } catch (e) {
      toast.show(errorMessage(e), 'error');
      setBusy(false);
    }
  };

  const block = () => {
    Alert.alert(
      `Block ${target.name}?`,
      "You won't see each other anywhere on Frinder, and any match or chat ends. They aren't told.",
      [
        { text: 'Cancel', style: 'cancel' },
        {
          text: 'Block',
          style: 'destructive',
          onPress: async () => {
            setBusy('block');
            try {
              await endpoints.block(target.id);
              toast.show(`${target.name} is blocked.`, 'success');
              reset();
              onDone('blocked');
            } catch (e) {
              toast.show(errorMessage(e), 'error');
              setBusy(false);
            }
          },
        },
      ],
    );
  };

  const unmatch = () => {
    if (!matchId) return;
    Alert.alert(`Unmatch ${target.name}?`, 'Your conversation will be deleted for both of you. This can\'t be undone.', [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Unmatch',
        style: 'destructive',
        onPress: async () => {
          setBusy('unmatch');
          try {
            await endpoints.unmatch(matchId);
            toast.show(`You unmatched ${target.name}.`);
            reset();
            onDone('unmatched');
          } catch (e) {
            toast.show(errorMessage(e), 'error');
            setBusy(false);
          }
        },
      },
    ]);
  };

  return (
    <Sheet
      visible={visible}
      onClose={close}
      title={step === 'menu' ? `${target.name}` : step === 'reason' ? `Report ${target.name}` : 'Anything else?'}
      subtitle={
        step === 'menu'
          ? 'Your safety comes first. These actions are private.'
          : step === 'reason'
            ? "Reports are anonymous. We'll also hide this person from you."
            : 'Details help our team act faster. Optional unless you chose "Something else".'
      }
    >
      <View style={styles.body}>
        {step === 'menu' ? (
          <>
            <Option icon="flag" color={theme.colors.danger} label="Report" sub="Fake, abusive, scam or underage" disabled={!!busy} onPress={() => setStep('reason')} />
            <Option icon="ban" color={theme.colors.warning} label="Block" sub="Stop seeing each other" busy={busy === 'block'} disabled={!!busy} onPress={block} />
            {matchId ? (
              <Option icon="heart-dislike" label="Unmatch" sub="End the match and delete the chat" busy={busy === 'unmatch'} disabled={!!busy} onPress={unmatch} />
            ) : null}
          </>
        ) : null}

        {step === 'reason'
          ? REPORT_REASONS.map((r) => (
              <Option
                key={r.value}
                icon={r.icon}
                label={r.label}
                onPress={() => {
                  setReason(r.value);
                  setStep('details');
                }}
              />
            ))
          : null}

        {step === 'details' ? (
          <>
            <TextField
              label="Details"
              value={details}
              onChangeText={setDetails}
              placeholder="What happened?"
              multiline
              maxCount={1000}
              style={styles.details}
              autoCapitalize="sentences"
            />
            <Button
              label="Send report"
              icon="send"
              variant="danger"
              loading={busy === 'report'}
              disabled={reason === 'other' && details.trim().length === 0}
              onPress={submitReport}
            />
            <Button label="Back" variant="ghost" onPress={() => setStep('reason')} />
          </>
        ) : null}
      </View>
    </Sheet>
  );
}

function Option({
  icon,
  color,
  label,
  sub,
  busy,
  disabled,
  onPress,
}: {
  icon: React.ComponentProps<typeof Ionicons>['name'];
  /** Solid block behind the icon; neutral when omitted. */
  color?: string;
  label: string;
  sub?: string;
  busy?: boolean;
  disabled?: boolean;
  onPress: () => void;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ busy: !!busy, disabled: !!disabled }}
      onPress={onPress}
      disabled={disabled}
      style={({ pressed }) => [styles.option, pressed && styles.optionPressed, disabled && !busy && styles.optionDisabled]}
    >
      <View style={[styles.optionIcon, color ? { backgroundColor: color } : null]}>
        <Ionicons name={icon} size={20} color={color ? theme.colors.ink : theme.colors.text} />
      </View>
      <View style={styles.flex}>
        <Text style={styles.optionLabel}>{label}</Text>
        {sub ? <Text style={styles.optionSub}>{sub}</Text> : null}
      </View>
      {busy ? <ActivityIndicator size="small" color={theme.colors.muted} /> : <Ionicons name="chevron-forward" size={18} color={theme.colors.faint} />}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  body: { marginTop: theme.space(2), gap: theme.space(0.5) },
  option: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: theme.space(1.5),
    paddingVertical: theme.space(1.5),
    paddingHorizontal: theme.space(1),
    borderRadius: theme.radius.md,
  },
  optionPressed: { backgroundColor: theme.colors.cardAlt },
  optionDisabled: { opacity: 0.4 },
  optionIcon: {
    width: 42,
    height: 42,
    borderRadius: 14,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.elevated,
  },
  optionLabel: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '600' },
  optionSub: { color: theme.colors.muted, fontSize: 13, marginTop: 2 },
  details: { minHeight: 110, textAlignVertical: 'top' },
});
