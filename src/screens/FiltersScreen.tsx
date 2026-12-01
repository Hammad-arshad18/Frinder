import { router } from 'expo-router';
import React, { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import type { DiscoveryFilters, Preference, RelationshipGoal } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { useToast } from '../components/Toast';
import { Button, Card, Chip, ChipRow, SectionTitle, Stepper, ToggleRow } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { activeFilterCount, MAX_FILTER_INTERESTS, NO_FILTERS } from '../lib/filters';
import { DISTANCE_OPTIONS, HEIGHT_MAX, HEIGHT_MIN, INTEREST_OPTIONS, RELATIONSHIP_GOALS } from '../lib/profileOptions';
import { theme } from '../theme';
import { errorMessage } from '../utils/errors';

const PREFERENCES: { value: Preference; label: string }[] = [
  { value: 'female', label: 'Women' },
  { value: 'male', label: 'Men' },
  { value: 'everyone', label: 'Everyone' },
];

const PHOTO_OPTIONS = [
  { value: 0, label: 'Any' },
  { value: 1, label: '1+' },
  { value: 2, label: '2+' },
  { value: 3, label: '3+' },
];

const formatHeight = (cm: number) => `${cm} cm`;

const DEFAULT_HEIGHT_MIN = 150;
const DEFAULT_HEIGHT_MAX = 200;

export default function FiltersScreen() {
  const { user, updateProfile } = useAuth();
  const toast = useToast();
  const prefs = user?.preferences;
  const [interestedIn, setInterestedIn] = useState<Preference | null>(user?.interested_in ?? 'everyone');
  const [ageMin, setAgeMin] = useState(prefs?.age_min ?? 18);
  const [ageMax, setAgeMax] = useState(prefs?.age_max ?? 60);
  const [distance, setDistance] = useState(prefs?.max_distance_km ?? 80);
  const [filters, setFilters] = useState<DiscoveryFilters>({ ...NO_FILTERS, ...prefs?.filters });
  const [saving, setSaving] = useState(false);

  const patch = (changes: Partial<DiscoveryFilters>) => setFilters((prev) => ({ ...prev, ...changes }));
  const heightOn = filters.height_min !== null || filters.height_max !== null;
  const heightMin = filters.height_min ?? DEFAULT_HEIGHT_MIN;
  const heightMax = filters.height_max ?? DEFAULT_HEIGHT_MAX;
  const active = activeFilterCount(filters);

  const toggleGoal = (goal: RelationshipGoal) =>
    patch({ goals: filters.goals.includes(goal) ? filters.goals.filter((g) => g !== goal) : [...filters.goals, goal] });

  const toggleInterest = (interest: string) => {
    if (filters.interests.includes(interest)) {
      patch({ interests: filters.interests.filter((i) => i !== interest) });
    } else if (filters.interests.length < MAX_FILTER_INTERESTS) {
      patch({ interests: [...filters.interests, interest] });
    }
  };

  const save = async () => {
    setSaving(true);
    try {
      await updateProfile({
        ...(interestedIn ? { interested_in: interestedIn } : {}),
        age_min: ageMin,
        age_max: ageMax,
        max_distance_km: distance,
        filters,
      });
      router.back();
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Screen
      scroll
      header={
        <Header
          title="Discovery"
          backIcon="close"
          right={
            active > 0 ? (
              <Button label="Reset" variant="ghost" size="sm" onPress={() => setFilters(NO_FILTERS)} />
            ) : undefined
          }
        />
      }
      footer={<Button label="Show me people" icon="flame" onPress={save} loading={saving} />}
    >
      <SectionTitle>Show me</SectionTitle>
      <ChipRow options={PREFERENCES} value={interestedIn} onChange={setInterestedIn} />

      <View style={styles.gap} />
      <SectionTitle>Age range</SectionTitle>
      <Card>
        <Text style={styles.big}>
          {ageMin} – {ageMax}
          {ageMax >= 99 ? '+' : ''}
        </Text>
        <Stepper label="From" value={ageMin} min={18} max={ageMax} onChange={setAgeMin} />
        <Stepper label="To" value={ageMax} min={ageMin} max={99} onChange={setAgeMax} />
        <Text style={styles.note}>People only see you if you also fit their age range.</Text>
      </Card>

      <View style={styles.gap} />
      <SectionTitle>Maximum distance</SectionTitle>
      <Card>
        <Text style={styles.big}>{distance} km</Text>
        <ChipRow options={DISTANCE_OPTIONS.map((d) => ({ value: d, label: `${d} km` }))} value={distance} onChange={setDistance} />
        <Stepper label="Fine-tune" value={distance} min={1} max={500} step={5} onChange={(v) => setDistance(Math.max(1, v))} format={(v) => `${v} km`} />
        {!user?.has_location ? (
          <Text style={styles.note}>Turn on location from the Discover tab so distance filtering can work.</Text>
        ) : (
          <Text style={styles.note}>Distances are approximate. Nobody ever sees your exact location.</Text>
        )}
      </Card>

      <View style={styles.gap} />
      <View style={styles.moreHead}>
        <Text style={styles.moreTitle}>More filters</Text>
        {active > 0 ? (
          <View style={styles.count}>
            <Text style={styles.countText}>{active} on</Text>
          </View>
        ) : null}
      </View>
      <Text style={styles.moreNote}>
        All optional, all free. Each one narrows your deck, so people who left that part of their profile blank won&apos;t show up while it&apos;s on.
      </Text>

      <SectionTitle>Looking for</SectionTitle>
      <View style={styles.chips}>
        {RELATIONSHIP_GOALS.map((goal) => (
          <Chip key={goal.value} label={goal.short} icon={goal.icon} selected={filters.goals.includes(goal.value)} onPress={() => toggleGoal(goal.value)} />
        ))}
      </View>
      <Text style={styles.hint}>{filters.goals.length ? 'Only people who want one of these.' : 'Any goal. Tap to choose one or more.'}</Text>

      <View style={styles.gap} />
      <SectionTitle>Height</SectionTitle>
      <Card style={styles.flush}>
        <ToggleRow
          icon="resize-outline"
          label="Filter by height"
          description={heightOn ? `${formatHeight(heightMin)} to ${formatHeight(heightMax)}` : 'Any height'}
          value={heightOn}
          onChange={(on) => patch(on ? { height_min: DEFAULT_HEIGHT_MIN, height_max: DEFAULT_HEIGHT_MAX } : { height_min: null, height_max: null })}
          last={!heightOn}
        />
        {heightOn ? (
          <View style={styles.inset}>
            <Stepper label="From" value={heightMin} min={HEIGHT_MIN} max={heightMax} onChange={(v) => patch({ height_min: v, height_max: heightMax })} format={formatHeight} />
            <Stepper label="To" value={heightMax} min={heightMin} max={HEIGHT_MAX} onChange={(v) => patch({ height_min: heightMin, height_max: v })} format={formatHeight} />
          </View>
        ) : null}
      </Card>

      <View style={styles.gap} />
      <SectionTitle>Interests</SectionTitle>
      <View style={styles.chips}>
        {INTEREST_OPTIONS.map((interest) => {
          const selected = filters.interests.includes(interest);
          return (
            <Chip
              key={interest}
              label={interest}
              selected={selected}
              disabled={!selected && filters.interests.length >= MAX_FILTER_INTERESTS}
              onPress={() => toggleInterest(interest)}
            />
          );
        })}
      </View>
      <Text style={styles.hint}>
        {filters.interests.length
          ? `People into at least one of these. ${filters.interests.length} of ${MAX_FILTER_INTERESTS} chosen.`
          : `Any interests. Choose up to ${MAX_FILTER_INTERESTS}.`}
      </Text>

      <View style={styles.gap} />
      <SectionTitle>Profile</SectionTitle>
      <Card style={styles.flush}>
        <ToggleRow
          icon="pulse-outline"
          label="Active this week"
          description="Skip people who haven't opened Frinder in 7 days"
          value={filters.active_recently}
          onChange={(v) => patch({ active_recently: v })}
        />
        <ToggleRow
          icon="reader-outline"
          label="Has a bio"
          description="Only people who wrote something about themselves"
          value={filters.has_bio}
          onChange={(v) => patch({ has_bio: v })}
        />
        <View style={styles.photos}>
          <Text style={styles.photosLabel}>Photos</Text>
          <ChipRow options={PHOTO_OPTIONS} value={filters.min_photos} onChange={(v) => patch({ min_photos: v })} />
        </View>
      </Card>
      <Text style={styles.hint}>Filters only shape your deck. Everyone who likes you still shows up in Likes.</Text>
    </Screen>
  );
}

const styles = StyleSheet.create({
  gap: { height: theme.space(2) },
  big: { color: theme.colors.text, fontFamily: theme.fonts.displayBold, fontSize: 40, lineHeight: 44, letterSpacing: -1.2, marginBottom: theme.space(1.5) },
  note: { color: theme.colors.faint, fontSize: 13, marginTop: theme.space(1.5), lineHeight: 18 },
  moreHead: { flexDirection: 'row', alignItems: 'center', gap: theme.space(1.25), marginTop: theme.space(2) },
  moreTitle: { color: theme.colors.text, fontFamily: theme.fonts.displayBold, fontSize: theme.font.title, lineHeight: 36, letterSpacing: -0.8 },
  count: {
    backgroundColor: theme.colors.accent,
    borderRadius: theme.radius.pill,
    paddingHorizontal: 10,
    paddingVertical: 4,
    transform: [{ rotate: '-4deg' }],
  },
  countText: { color: theme.colors.ink, fontSize: theme.font.xs, fontWeight: '800' },
  moreNote: { color: theme.colors.muted, fontSize: theme.font.sm, lineHeight: 20, marginTop: theme.space(0.75), marginBottom: theme.space(2.5) },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: theme.space(1) },
  hint: { color: theme.colors.faint, fontSize: 13, lineHeight: 18, marginTop: theme.space(1.25) },
  flush: { paddingVertical: 0 },
  inset: { paddingBottom: theme.space(1) },
  photos: { paddingVertical: theme.space(1.75), gap: theme.space(1.25) },
  photosLabel: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '600' },
});
