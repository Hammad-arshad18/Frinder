import type { RelationshipGoal } from '../api/types';

export const INTEREST_OPTIONS = [
  'Coffee', 'Hiking', 'Travel', 'Cooking', 'Photography', 'Gaming', 'Yoga', 'Music',
  'Books', 'Movies', 'Art', 'Running', 'Cricket', 'Football', 'Dogs', 'Cats',
  'Foodie', 'Dancing', 'Tech', 'Fashion', 'Gym', 'Poetry', 'Board games', 'Road trips',
  'Swimming', 'Cycling', 'Podcasts', 'Volunteering', 'Languages', 'Gardening',
];

export const PROMPT_QUESTIONS = [
  'My ideal Sunday',
  'Two truths and a lie',
  "I'm looking for",
  'Green flags I look for',
  'The way to win me over',
  'My most irrational fear',
  'A shower thought I recently had',
  "I'll fall for you if",
  'My simple pleasures',
  'Best travel story',
];

export const DISTANCE_OPTIONS = [5, 10, 25, 50, 80, 150, 300];

export const RELATIONSHIP_GOALS: {
  value: RelationshipGoal;
  label: string;
  short: string;
  icon: 'heart' | 'heart-half' | 'sparkles' | 'wine' | 'people' | 'compass';
}[] = [
  { value: 'long_term', label: 'Long-term partner', short: 'Long-term', icon: 'heart' },
  { value: 'long_term_open', label: 'Long-term, open to short', short: 'Long-term, open', icon: 'heart-half' },
  { value: 'short_term_open', label: 'Short-term, open to long', short: 'Short-term, open', icon: 'sparkles' },
  { value: 'short_term', label: 'Short-term fun', short: 'Short-term', icon: 'wine' },
  { value: 'friends', label: 'New friends', short: 'New friends', icon: 'people' },
  { value: 'figuring_out', label: 'Still figuring it out', short: 'Figuring it out', icon: 'compass' },
];

export function goalOf(value: RelationshipGoal | null | undefined) {
  return RELATIONSHIP_GOALS.find((g) => g.value === value) ?? null;
}

export const HEIGHT_MIN = 120;
export const HEIGHT_MAX = 230;
