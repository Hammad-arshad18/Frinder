import { router } from 'expo-router';
import React, { useRef, useState } from 'react';
import { StyleSheet, Text, type TextInputInstance, View } from 'react-native';
import Animated, { FadeInRight } from 'react-native-reanimated';
import type { Gender, Preference } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { Banner, Button, Checkbox, ChipRow, ProgressBar, TextField } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { ageFrom, maskDate } from '../lib/format';
import { display, theme } from '../theme';
import { errorMessage, fieldError } from '../utils/errors';

const GENDERS: { value: Gender; label: string }[] = [
  { value: 'female', label: 'Woman' },
  { value: 'male', label: 'Man' },
  { value: 'non_binary', label: 'Non-binary' },
  { value: 'other', label: 'Other' },
];

const PREFERENCES: { value: Preference; label: string }[] = [
  { value: 'female', label: 'Women' },
  { value: 'male', label: 'Men' },
  { value: 'everyone', label: 'Everyone' },
];

const STEPS = ['About you', 'Who you want to meet', 'Your account'];

/** Which step a server-side validation error belongs to. */
const FIELD_STEP: Record<string, number> = {
  name: 0,
  birthdate: 0,
  gender: 1,
  interested_in: 1,
  email: 2,
  password: 2,
  accept_terms: 2,
  confirm_age: 2,
};

export default function RegisterScreen() {
  const { signUp } = useAuth();
  const [step, setStep] = useState(0);
  const [name, setName] = useState('');
  const [birthdate, setBirthdate] = useState('');
  const [gender, setGender] = useState<Gender | null>(null);
  const [interestedIn, setInterestedIn] = useState<Preference | null>(null);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [acceptTerms, setAcceptTerms] = useState(false);
  const [confirmAge, setConfirmAge] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const birthRef = useRef<TextInputInstance>(null);
  const passwordRef = useRef<TextInputInstance>(null);
  const confirmRef = useRef<TextInputInstance>(null);

  const age = ageFrom(birthdate);
  const birthdateHint =
    birthdate.length === 10 && age === null
      ? 'That date doesn\'t look right.'
      : age !== null && age < 18
        ? 'You must be 18 or older to use Frinder.'
        : undefined;

  const stepValid = [
    name.trim().length >= 1 && age !== null && age >= 18 && age < 100,
    !!gender && !!interestedIn,
    /\S+@\S+\.\S+/.test(email.trim()) &&
      password.length >= 8 &&
      /[A-Za-z]/.test(password) &&
      /\d/.test(password) &&
      password === confirm &&
      acceptTerms &&
      confirmAge,
  ][step];

  const next = async () => {
    if (!stepValid) return;
    if (step < 2) {
      setStep(step + 1);
      return;
    }

    setLoading(true);
    setError(null);
    try {
      await signUp({
        name: name.trim(),
        email: email.trim().toLowerCase(),
        password,
        password_confirmation: confirm,
        birthdate,
        gender: gender!,
        interested_in: interestedIn!,
        accept_terms: acceptTerms,
        confirm_age: confirmAge,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
      });
    } catch (e) {
      setError(e);
      // Jump back to the first step that has a server error.
      const firstField = Object.keys((e as { errors?: object })?.errors ?? {})[0];
      if (firstField && FIELD_STEP[firstField] !== undefined) setStep(FIELD_STEP[firstField]);
    } finally {
      setLoading(false);
    }
  };

  const back = () => (step === 0 ? router.back() : setStep(step - 1));
  const generalError = error && !Object.keys((error as { errors?: object })?.errors ?? {}).length ? errorMessage(error) : null;

  return (
    <Screen
      scroll
      header={
        <View>
          <Header title={`Step ${step + 1} of 3`} onBack={back} />
          <View style={styles.progress}>
            <ProgressBar value={((step + 1) / 3) * 100} />
          </View>
        </View>
      }
      footer={
        <Button
          label={step < 2 ? 'Continue' : 'Create my account'}
          icon={step < 2 ? 'arrow-forward' : 'sparkles'}
          onPress={next}
          loading={loading}
          disabled={!stepValid}
        />
      }
    >
      <Animated.View key={step} entering={FadeInRight.duration(260)}>
        <Text style={styles.title} accessibilityRole="header">
          {STEPS[step]}
        </Text>

        {generalError ? <Banner tone="danger" text={generalError} /> : null}

        {step === 0 ? (
          <View style={styles.section}>
            <Text style={styles.subtitle}>This is how you&apos;ll appear on Frinder.</Text>
            <TextField
              label="First name"
              value={name}
              onChangeText={setName}
              placeholder="Alex"
              autoCapitalize="words"
              autoComplete="given-name"
              returnKeyType="next"
              onSubmitEditing={() => birthRef.current?.focus()}
              maxLength={60}
              error={fieldError(error, 'name')}
            />
            <TextField
              ref={birthRef}
              label="Birthday"
              value={birthdate}
              onChangeText={(t) => setBirthdate(maskDate(t))}
              placeholder="YYYY-MM-DD"
              keyboardType="number-pad"
              maxLength={10}
              hint={age !== null && age >= 18 ? `You're ${age}. Only your age is shown, never your birthday.` : 'Only your age is shown on your profile.'}
              error={birthdateHint ?? fieldError(error, 'birthdate')}
            />
          </View>
        ) : null}

        {step === 1 ? (
          <View style={styles.section}>
            <Text style={styles.subtitle}>You can change these any time in settings.</Text>
            <Text style={styles.label}>I am a</Text>
            <ChipRow options={GENDERS} value={gender} onChange={setGender} />
            <Text style={[styles.label, styles.spaced]}>Show me</Text>
            <ChipRow options={PREFERENCES} value={interestedIn} onChange={setInterestedIn} />
          </View>
        ) : null}

        {step === 2 ? (
          <View style={styles.section}>
            <Text style={styles.subtitle}>We&apos;ll email you a code to confirm it&apos;s really you.</Text>
            <TextField
              label="Email"
              icon="mail-outline"
              value={email}
              onChangeText={setEmail}
              keyboardType="email-address"
              autoComplete="email"
              textContentType="emailAddress"
              placeholder="you@example.com"
              returnKeyType="next"
              onSubmitEditing={() => passwordRef.current?.focus()}
              error={fieldError(error, 'email')}
            />
            <TextField
              ref={passwordRef}
              label="Password"
              icon="lock-closed-outline"
              value={password}
              onChangeText={setPassword}
              secureTextEntry
              autoComplete="new-password"
              textContentType="newPassword"
              returnKeyType="next"
              onSubmitEditing={() => confirmRef.current?.focus()}
              hint="At least 8 characters with a letter and a number."
              error={fieldError(error, 'password')}
            />
            <TextField
              ref={confirmRef}
              label="Confirm password"
              icon="lock-closed-outline"
              value={confirm}
              onChangeText={setConfirm}
              secureTextEntry
              autoComplete="new-password"
              error={confirm.length > 0 && confirm !== password ? 'Passwords don\'t match.' : undefined}
            />

            <Checkbox checked={confirmAge} onChange={setConfirmAge}>
              <Text style={styles.check}>I confirm I am 18 or older.</Text>
            </Checkbox>
            <Checkbox checked={acceptTerms} onChange={setAcceptTerms}>
              <Text style={styles.check}>
                I agree to the{' '}
                <Text style={styles.link} onPress={() => router.push('/legal/terms')}>
                  Terms
                </Text>
                ,{' '}
                <Text style={styles.link} onPress={() => router.push('/legal/privacy')}>
                  Privacy Policy
                </Text>{' '}
                and{' '}
                <Text style={styles.link} onPress={() => router.push('/legal/guidelines')}>
                  Community Guidelines
                </Text>
                .
              </Text>
            </Checkbox>
            {fieldError(error, 'accept_terms') || fieldError(error, 'confirm_age') ? (
              <Text style={styles.error}>{fieldError(error, 'accept_terms') ?? fieldError(error, 'confirm_age')}</Text>
            ) : null}
          </View>
        ) : null}
      </Animated.View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  progress: { paddingHorizontal: theme.space(3), paddingBottom: theme.space(1) },
  title: { color: theme.colors.text, ...display.title },
  subtitle: { color: theme.colors.muted, fontSize: theme.font.md, marginBottom: theme.space(3), lineHeight: 21 },
  section: { marginTop: theme.space(0.75) },
  label: { color: theme.colors.muted, fontSize: theme.font.sm, fontWeight: '600', marginBottom: theme.space(1.25) },
  spaced: { marginTop: theme.space(3) },
  check: { color: theme.colors.text, fontSize: theme.font.md, lineHeight: 22 },
  link: { color: theme.colors.accent, fontWeight: '600' },
  error: { color: theme.colors.danger, fontSize: theme.font.xs, marginTop: theme.space(0.5) },
});
