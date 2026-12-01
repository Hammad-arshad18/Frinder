import { Ionicons } from '@expo/vector-icons';
import React from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { squircle, theme } from '../theme';

/** The app mark: an ink flame on a pink block. */
export function BrandMark({ size = 72 }: { size?: number }) {
  return (
    <View style={[styles.mark, { width: size, height: size, borderRadius: size * 0.32 }]}>
      <Ionicons name="flame" size={size * 0.56} color={theme.colors.ink} />
    </View>
  );
}

export function Wordmark({ size = 28 }: { size?: number }) {
  return (
    <View style={styles.row} accessibilityRole="header" accessibilityLabel="Frinder">
      <Ionicons name="flame" size={size * 0.9} color={theme.colors.accent} />
      <Text style={[styles.word, { fontSize: size, lineHeight: size * 1.15 }]}>frinder</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  mark: { alignItems: 'center', justifyContent: 'center', backgroundColor: theme.colors.accent, ...squircle },
  row: { flexDirection: 'row', alignItems: 'center', gap: 3 },
  word: { color: theme.colors.text, fontFamily: theme.fonts.displayBold, letterSpacing: -1 },
});
