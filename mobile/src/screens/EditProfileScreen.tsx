import { Ionicons } from '@expo/vector-icons';
import { Image } from 'expo-image';
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import * as ImagePicker from 'expo-image-picker';
import { router } from 'expo-router';
import React, { useState } from 'react';
import { ActivityIndicator, Alert, Linking, Pressable, StyleSheet, Text, View } from 'react-native';
import { endpoints } from '../api/endpoints';
import type { Gender, PhotoItem, Preference, Prompt, RelationshipGoal } from '../api/types';
import { Header } from '../components/Header';
import { Screen } from '../components/Screen';
import { Sheet } from '../components/Sheet';
import { useToast } from '../components/Toast';
import { Button, Chip, ChipRow, SectionTitle, Stepper, TextField } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { haptic } from '../lib/haptics';
import { heightLabel } from '../lib/format';
import { HEIGHT_MAX, HEIGHT_MIN, INTEREST_OPTIONS, PROMPT_QUESTIONS, RELATIONSHIP_GOALS } from '../lib/profileOptions';
import { theme } from '../theme';
import { errorMessage, fieldError } from '../utils/errors';

const MAX_PHOTOS = 6;
const MAX_INTERESTS = 10;
const MAX_PROMPTS = 3;
const MAX_EDGE = 1440;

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

/** Resize to ≤1440px and re-encode as JPEG on-device (drops EXIF/GPS and converts HEIC). */
async function prepare(asset: ImagePicker.ImagePickerAsset): Promise<string> {
  const longest = Math.max(asset.width ?? 0, asset.height ?? 0);
  const context = ImageManipulator.manipulate(asset.uri);
  if (longest > MAX_EDGE) {
    context.resize(asset.width >= asset.height ? { width: MAX_EDGE } : { height: MAX_EDGE });
  }
  const rendered = await context.renderAsync();
  const result = await rendered.saveAsync({ compress: 0.82, format: SaveFormat.JPEG });
  return result.uri;
}

export default function EditProfileScreen() {
  const { user, setUser, updateProfile } = useAuth();
  const toast = useToast();

  const [name, setName] = useState(user?.name ?? '');
  const [jobTitle, setJobTitle] = useState(user?.job_title ?? '');
  const [city, setCity] = useState(user?.city ?? '');
  const [bio, setBio] = useState(user?.bio ?? '');
  const [gender, setGender] = useState<Gender | null>(user?.gender ?? null);
  const [interestedIn, setInterestedIn] = useState<Preference | null>(user?.interested_in ?? null);
  const [interests, setInterests] = useState<string[]>(user?.interests ?? []);
  const [prompts, setPrompts] = useState<Prompt[]>(user?.prompts ?? []);
  const [goal, setGoal] = useState<RelationshipGoal | null>(user?.relationship_goal ?? null);
  const [height, setHeight] = useState<number | null>(user?.height_cm ?? null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [uploading, setUploading] = useState(false);
  const [photoMenu, setPhotoMenu] = useState<PhotoItem | null>(null);
  /** The photo being reordered or deleted; it shows a spinner and nothing else can be started. */
  const [photoBusy, setPhotoBusy] = useState<number | null>(null);
  const [promptPicker, setPromptPicker] = useState<number | null>(null);
  const [guidelinesSeen, setGuidelinesSeen] = useState(false);

  if (!user) return null;
  const photos = user.photo_items ?? [];

  const toggleInterest = (value: string) => {
    setInterests((prev) =>
      prev.includes(value) ? prev.filter((i) => i !== value) : prev.length >= MAX_INTERESTS ? prev : [...prev, value],
    );
  };

  const save = async () => {
    setSaving(true);
    setError(null);
    try {
      await updateProfile({
        name: name.trim(),
        job_title: jobTitle.trim() || null,
        city: city.trim() || null,
        bio: bio.trim() || null,
        ...(gender ? { gender } : {}),
        ...(interestedIn ? { interested_in: interestedIn } : {}),
        interests,
        relationship_goal: goal,
        height_cm: height,
        prompts: prompts.filter((p) => p.answer.trim().length > 0),
      });
      haptic.success();
      toast.show('Profile saved', 'success');
      router.back();
    } catch (e) {
      setError(e);
      toast.show(errorMessage(e), 'error');
    } finally {
      setSaving(false);
    }
  };

  // ------------------------------------------------------------ photos

  const pick = async (source: 'library' | 'camera') => {
    const permission =
      source === 'camera'
        ? await ImagePicker.requestCameraPermissionsAsync()
        : await ImagePicker.requestMediaLibraryPermissionsAsync();

    if (!permission.granted) {
      Alert.alert(
        source === 'camera' ? 'Camera access needed' : 'Photo access needed',
        'Allow access in Settings to add photos to your profile.',
        [
          { text: 'Not now', style: 'cancel' },
          { text: 'Open Settings', onPress: () => Linking.openSettings() },
        ],
      );
      return;
    }

    const options: ImagePicker.ImagePickerOptions = {
      mediaTypes: ['images'],
      allowsEditing: true,
      aspect: [4, 5],
      quality: 1,
      exif: false,
    };
    const result =
      source === 'camera' ? await ImagePicker.launchCameraAsync(options) : await ImagePicker.launchImageLibraryAsync(options);

    if (result.canceled || !result.assets[0]) return;

    setUploading(true);
    try {
      const uri = await prepare(result.assets[0]);
      const updated = await endpoints.uploadPhoto(uri);
      setUser(updated);
      haptic.success();
      const newest = updated.photo_items?.[updated.photo_items.length - 1];
      toast.show(newest?.status === 'pending' ? 'Uploaded — it will appear once reviewed.' : 'Photo added', 'success');
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setUploading(false);
    }
  };

  const addPhoto = () => {
    const choose = () =>
      Alert.alert('Add a photo', undefined, [
        { text: 'Choose from library', onPress: () => pick('library') },
        { text: 'Take a photo', onPress: () => pick('camera') },
        { text: 'Cancel', style: 'cancel' },
      ]);

    if (guidelinesSeen) {
      choose();
      return;
    }
    Alert.alert(
      'Photo guidelines',
      '• Show your face clearly\n• Only photos of you (no kids on their own)\n• No nudity, violence or hate symbols\n\nPhotos are reviewed before others can see them.',
      [
        { text: 'Read guidelines', onPress: () => router.push('/legal/guidelines') },
        {
          text: 'Got it',
          onPress: () => {
            setGuidelinesSeen(true);
            choose();
          },
        },
      ],
    );
  };

  const makePrimary = async (photo: PhotoItem) => {
    setPhotoMenu(null);
    if (photoBusy !== null) return;
    const ids = [photo.id, ...photos.filter((p) => p.id !== photo.id).map((p) => p.id)];
    setPhotoBusy(photo.id);
    try {
      setUser(await endpoints.reorderPhotos(ids));
      haptic.success();
    } catch (e) {
      toast.show(errorMessage(e), 'error');
    } finally {
      setPhotoBusy(null);
    }
  };

  const removePhoto = (photo: PhotoItem) => {
    setPhotoMenu(null);
    Alert.alert('Delete this photo?', "It'll be removed from your profile straight away.", [
      { text: 'Cancel', style: 'cancel' },
      {
        text: 'Delete',
        style: 'destructive',
        onPress: async () => {
          if (photoBusy !== null) return;
          setPhotoBusy(photo.id);
          try {
            setUser(await endpoints.deletePhoto(photo.id));
          } catch (e) {
            toast.show(errorMessage(e), 'error');
          } finally {
            setPhotoBusy(null);
          }
        },
      },
    ]);
  };

  // ------------------------------------------------------------ prompts

  const choosePrompt = (question: string) => {
    if (promptPicker === null) return;
    setPrompts((prev) => {
      const next = [...prev];
      if (promptPicker >= next.length) next.push({ question, answer: '' });
      else next[promptPicker] = { ...next[promptPicker], question };
      return next;
    });
    setPromptPicker(null);
  };

  const usedQuestions = new Set(prompts.map((p) => p.question));

  return (
    <Screen
      scroll
      header={<Header title="Edit profile" />}
      footer={<Button label="Save changes" icon="checkmark" onPress={save} loading={saving} disabled={!name.trim()} />}
    >
      <SectionTitle>{`Photos (${photos.length} of ${MAX_PHOTOS})`}</SectionTitle>
      <View style={styles.grid}>
        {Array.from({ length: MAX_PHOTOS }).map((_, i) => {
          const photo = photos[i];
          if (photo) {
            return (
              <Pressable
                key={photo.id}
                style={[styles.slot, i === 0 && styles.slotMain]}
                onPress={() => setPhotoMenu(photo)}
                disabled={photoBusy !== null}
                accessibilityRole="button"
                accessibilityLabel={`Photo ${i + 1}${i === 0 ? ', main photo' : ''}${photo.status === 'pending' ? ', in review' : ''}. Tap for options`}
              >
                <Image
                  source={{ uri: photo.thumb_url }}
                  style={[StyleSheet.absoluteFill, photo.placeholder_color ? { backgroundColor: photo.placeholder_color } : null]}
                  contentFit="cover"
                  transition={150}
                />
                {i === 0 ? (
                  <View style={styles.mainTag}>
                    <Text style={styles.mainTagText}>Main</Text>
                  </View>
                ) : null}
                {photo.status && photo.status !== 'approved' ? (
                  <View style={[styles.status, photo.status === 'rejected' && styles.statusRejected]}>
                    <Ionicons name={photo.status === 'pending' ? 'hourglass-outline' : 'close-circle'} size={12} color={theme.colors.white} />
                    <Text style={styles.statusText}>{photo.status === 'pending' ? 'In review' : 'Rejected'}</Text>
                  </View>
                ) : null}
                {photoBusy === photo.id ? (
                  <View style={[StyleSheet.absoluteFill, styles.slotBusy]}>
                    <ActivityIndicator color={theme.colors.white} />
                  </View>
                ) : null}
              </Pressable>
            );
          }
          const isNext = i === photos.length;
          return (
            <Pressable
              key={`empty-${i}`}
              style={[styles.slot, styles.slotEmpty, i === 0 && styles.slotMain]}
              onPress={addPhoto}
              disabled={!isNext || uploading}
              accessibilityRole="button"
              accessibilityLabel="Add photo"
            >
              {isNext && uploading ? (
                <ActivityIndicator color={theme.colors.accent} />
              ) : (
                <View style={[styles.addIcon, !isNext && styles.addIconMuted]}>
                  <Ionicons name="add" size={24} color={isNext ? theme.colors.ink : theme.colors.faint} />
                </View>
              )}
            </Pressable>
          );
        })}
      </View>
      <Text style={styles.hint}>Tap a photo to make it your main one or delete it. 3+ photos get far more matches.</Text>

      <SectionTitle>About you</SectionTitle>
      <TextField label="First name" value={name} onChangeText={setName} autoCapitalize="words" maxLength={60} error={fieldError(error, 'name')} />
      <TextField label="Job title" value={jobTitle} onChangeText={setJobTitle} placeholder="What do you do?" autoCapitalize="words" maxLength={80} />
      <TextField label="City" icon="location-outline" value={city} onChangeText={setCity} placeholder="Where do you live?" autoCapitalize="words" maxLength={80} />
      <TextField
        label="Bio"
        value={bio}
        onChangeText={setBio}
        placeholder="A few lines about you — what makes you laugh, what you're into…"
        multiline
        maxCount={500}
        maxLength={500}
        style={styles.bio}
        autoCapitalize="sentences"
        error={fieldError(error, 'bio')}
      />

      <SectionTitle>Looking for</SectionTitle>
      <View style={styles.chips}>
        {RELATIONSHIP_GOALS.map((g) => (
          <Chip
            key={g.value}
            label={g.label}
            icon={g.icon}
            selected={goal === g.value}
            onPress={() => setGoal((current) => (current === g.value ? null : g.value))}
          />
        ))}
      </View>
      <Text style={styles.hint}>Shown on your card so nobody has to guess. Tap again to hide it.</Text>

      <SectionTitle>Height</SectionTitle>
      {height ? (
        <View>
          <Stepper
            label="Your height"
            value={height}
            min={HEIGHT_MIN}
            max={HEIGHT_MAX}
            onChange={setHeight}
            format={(v) => heightLabel(v) ?? ''}
          />
          <Text style={[styles.hint, styles.link]} onPress={() => setHeight(null)} accessibilityRole="button">
            Don&apos;t show my height
          </Text>
        </View>
      ) : (
        <Button label="Add your height" icon="resize-outline" variant="secondary" size="sm" onPress={() => setHeight(170)} style={styles.addPrompt} />
      )}

      <SectionTitle>{`Prompts (${prompts.length} of ${MAX_PROMPTS})`}</SectionTitle>
      {prompts.map((p, i) => (
        <View key={`${p.question}-${i}`} style={styles.prompt}>
          <View style={styles.promptHead}>
            <Text style={styles.promptQ} onPress={() => setPromptPicker(i)}>
              {p.question} <Ionicons name="chevron-down" size={13} />
            </Text>
            <Pressable
              hitSlop={10}
              onPress={() => setPrompts((prev) => prev.filter((_, j) => j !== i))}
              accessibilityRole="button"
              accessibilityLabel={`Remove prompt ${p.question}`}
            >
              <Ionicons name="close" size={18} color={theme.colors.muted} />
            </Pressable>
          </View>
          <TextField
            value={p.answer}
            onChangeText={(answer) => setPrompts((prev) => prev.map((x, j) => (j === i ? { ...x, answer } : x)))}
            placeholder="Your answer"
            multiline
            maxLength={300}
            autoCapitalize="sentences"
          />
        </View>
      ))}
      {prompts.length < MAX_PROMPTS ? (
        <Button label="Add a prompt" icon="add" variant="secondary" size="sm" onPress={() => setPromptPicker(prompts.length)} style={styles.addPrompt} />
      ) : null}

      <SectionTitle>{`Interests (${interests.length} of ${MAX_INTERESTS})`}</SectionTitle>
      <View style={styles.chips}>
        {INTEREST_OPTIONS.map((option) => (
          <Chip
            key={option}
            label={option}
            selected={interests.includes(option)}
            disabled={!interests.includes(option) && interests.length >= MAX_INTERESTS}
            onPress={() => toggleInterest(option)}
          />
        ))}
      </View>

      <SectionTitle>I am</SectionTitle>
      <ChipRow options={GENDERS} value={gender} onChange={setGender} />
      <View style={styles.gap} />
      <SectionTitle>Show me</SectionTitle>
      <ChipRow options={PREFERENCES} value={interestedIn} onChange={setInterestedIn} />

      <Sheet visible={!!photoMenu} onClose={() => setPhotoMenu(null)} title="Photo options">
        <View style={styles.sheet}>
          {photoMenu?.status === 'rejected' && photoMenu.rejection_reason ? (
            <Text style={styles.rejected}>Removed: {photoMenu.rejection_reason}</Text>
          ) : null}
          {photoMenu && photos[0]?.id !== photoMenu.id ? (
            <Button label="Make main photo" icon="star-outline" variant="secondary" onPress={() => makePrimary(photoMenu)} />
          ) : null}
          {photoMenu ? <Button label="Delete photo" icon="trash-outline" variant="danger" onPress={() => removePhoto(photoMenu)} /> : null}
          <Button label="Cancel" variant="ghost" onPress={() => setPhotoMenu(null)} />
        </View>
      </Sheet>

      <Sheet visible={promptPicker !== null} onClose={() => setPromptPicker(null)} title="Pick a prompt">
        <View style={styles.sheet}>
          {PROMPT_QUESTIONS.filter((q) => !usedQuestions.has(q) || prompts[promptPicker ?? -1]?.question === q).map((q) => (
            <Pressable key={q} onPress={() => choosePrompt(q)} style={styles.promptOption} accessibilityRole="button">
              <Text style={styles.promptOptionText}>{q}</Text>
              <Ionicons name="chevron-forward" size={16} color={theme.colors.faint} />
            </Pressable>
          ))}
        </View>
      </Sheet>
    </Screen>
  );
}

const styles = StyleSheet.create({
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: theme.space(1) },
  slot: {
    width: '31.5%',
    aspectRatio: 0.8,
    borderRadius: theme.radius.lg,
    overflow: 'hidden',
    backgroundColor: theme.colors.card,
  },
  slotMain: {},
  slotEmpty: { alignItems: 'center', justifyContent: 'center' },
  slotBusy: { alignItems: 'center', justifyContent: 'center', backgroundColor: theme.colors.overlay },
  addIcon: {
    width: 38,
    height: 38,
    borderRadius: 19,
    backgroundColor: theme.colors.white,
    alignItems: 'center',
    justifyContent: 'center',
  },
  addIconMuted: { backgroundColor: theme.colors.cardAlt },
  mainTag: {
    position: 'absolute',
    left: 8,
    top: 8,
    backgroundColor: theme.colors.accent,
    paddingHorizontal: 9,
    paddingVertical: 3,
    borderRadius: theme.radius.pill,
    transform: [{ rotate: '-4deg' }],
  },
  mainTagText: { color: theme.colors.ink, fontSize: 11, fontWeight: '800' },
  status: {
    position: 'absolute',
    left: 6,
    right: 6,
    bottom: 6,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 4,
    backgroundColor: 'rgba(0,0,0,0.65)',
    paddingVertical: 3,
    borderRadius: theme.radius.pill,
  },
  statusRejected: { backgroundColor: theme.colors.dangerDeep },
  statusText: { color: theme.colors.white, fontSize: 11, fontWeight: '700' },
  hint: { color: theme.colors.faint, fontSize: theme.font.xs, marginTop: theme.space(1), marginBottom: theme.space(2), lineHeight: 17 },
  link: { color: theme.colors.accent, fontWeight: '600', marginTop: 0 },
  bio: { minHeight: 110, textAlignVertical: 'top' },
  prompt: {
    marginBottom: theme.space(0.5),
  },
  promptHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: theme.space(1), paddingHorizontal: 4 },
  promptQ: { color: theme.colors.text, fontSize: theme.font.md, fontWeight: '700', flex: 1 },
  addPrompt: { alignSelf: 'flex-start', marginBottom: theme.space(2) },
  chips: { flexDirection: 'row', flexWrap: 'wrap', gap: theme.space(1), marginBottom: theme.space(2) },
  gap: { height: theme.space(2) },
  sheet: { marginTop: theme.space(2), gap: theme.space(1) },
  rejected: { color: theme.colors.danger, marginBottom: theme.space(1) },
  promptOption: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingVertical: theme.space(1.5),
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: theme.colors.border,
  },
  promptOptionText: { color: theme.colors.text, fontSize: theme.font.md },
});
