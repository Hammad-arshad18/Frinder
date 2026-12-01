import * as Location from 'expo-location';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Platform } from 'react-native';
import { endpoints } from '../api/endpoints';
import { useAuth } from '../context/AuthContext';

type State = 'unknown' | 'granted' | 'denied' | 'blocked';

/**
 * Shares an approximate location with the API (rounded server-side to ~100 m).
 * Never prompts on its own: `request()` is called from an explicit "Enable location" action.
 * When permission already exists, the location is refreshed silently once per app session.
 */
export function useLocationSync(onUpdated?: () => void) {
  const { setUser } = useAuth();
  const [permission, setPermission] = useState<State>('unknown');
  const [busy, setBusy] = useState(false);
  const synced = useRef(false);

  const push = useCallback(async () => {
    const position = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.Balanced });
    const { latitude, longitude } = position.coords;

    let city: string | null = null;
    if (Platform.OS !== 'web') {
      try {
        const [place] = await Location.reverseGeocodeAsync({ latitude, longitude });
        city = place?.city ?? place?.subregion ?? place?.region ?? null;
      } catch {
        city = null;
      }
    }

    const updated = await endpoints.updateLocation(latitude, longitude, city);
    setUser(updated);
    onUpdated?.();
  }, [onUpdated, setUser]);

  useEffect(() => {
    Location.getForegroundPermissionsAsync()
      .then(async (perm) => {
        if (perm.granted) {
          setPermission('granted');
          if (!synced.current) {
            synced.current = true;
            await push().catch(() => {});
          }
        } else {
          setPermission(perm.canAskAgain ? 'unknown' : 'blocked');
        }
      })
      .catch(() => {});
  }, [push]);

  const request = useCallback(async () => {
    setBusy(true);
    try {
      const perm = await Location.requestForegroundPermissionsAsync();
      if (!perm.granted) {
        setPermission(perm.canAskAgain ? 'denied' : 'blocked');
        return false;
      }
      setPermission('granted');
      synced.current = true;
      await push();
      return true;
    } finally {
      setBusy(false);
    }
  }, [push]);

  return { permission, request, busy };
}
