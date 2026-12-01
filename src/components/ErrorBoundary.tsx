import { Ionicons } from '@expo/vector-icons';
import type { ErrorBoundaryProps } from 'expo-router';
import React from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { display, squircle, theme } from '../theme';
import { Button } from './ui';

/** Root error boundary (exported from the root layout) — never a white screen. */
export function AppErrorBoundary({ error, retry }: ErrorBoundaryProps) {
  return (
    <View style={styles.root}>
      <View style={styles.sticker}>
        <Ionicons name="heart-dislike" size={40} color={theme.colors.ink} />
      </View>
      <Text style={styles.title}>Something broke</Text>
      <Text style={styles.text}>
        Sorry about that. Try again — if it keeps happening, restart the app.
      </Text>
      {__DEV__ ? <Text style={styles.debug}>{error.message}</Text> : null}
      <Button label="Try again" icon="refresh" onPress={retry} style={styles.button} />
    </View>
  );
}

const styles = StyleSheet.create({
  root: {
    flex: 1,
    backgroundColor: theme.colors.bg,
    alignItems: 'center',
    justifyContent: 'center',
    padding: theme.space(4),
    gap: theme.space(1.5),
  },
  sticker: {
    width: 92,
    height: 92,
    borderRadius: 30,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: theme.colors.lilac,
    transform: [{ rotate: '-6deg' }],
    marginBottom: theme.space(1.5),
    ...squircle,
  },
  title: { color: theme.colors.text, ...display.heading },
  text: { color: theme.colors.muted, textAlign: 'center', fontSize: theme.font.md, lineHeight: 23 },
  debug: { color: theme.colors.faint, fontSize: theme.font.xs, textAlign: 'center' },
  button: { alignSelf: 'stretch', marginTop: theme.space(2) },
});
