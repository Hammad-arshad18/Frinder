import type { DiscoveryFilters } from '../api/types';

export const NO_FILTERS: DiscoveryFilters = {
  goals: [],
  height_min: null,
  height_max: null,
  interests: [],
  active_recently: false,
  has_bio: false,
  min_photos: 0,
};

export const MAX_FILTER_INTERESTS = 5;

/** How many of the optional filters are switched on. Age, distance and "show me" always apply. */
export function activeFilterCount(filters: DiscoveryFilters | undefined | null): number {
  if (!filters) return 0;
  return [
    filters.goals.length > 0,
    filters.height_min !== null || filters.height_max !== null,
    filters.interests.length > 0,
    filters.active_recently,
    filters.has_bio,
    filters.min_photos > 0,
  ].filter(Boolean).length;
}
