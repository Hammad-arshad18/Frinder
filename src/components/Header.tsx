import { router } from 'expo-router';
import React from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { theme } from '../theme';
import { IconButton } from './ui';

/** Simple screen header: back button, centred title, optional right action. */
export function Header({
  title,
  right,
  onBack,
  backIcon = 'chevron-back',
}: {
  title?: string;
  right?: React.ReactNode;
  onBack?: () => void;
  backIcon?: 'chevron-back' | 'close';
}) {
  return (
    <View style={styles.header}>
      <IconButton
        icon={backIcon}
        label={backIcon === 'close' ? 'Close' : 'Back'}
        onPress={onBack ?? (() => (router.canGoBack() ? router.back() : router.replace('/')))}
      />
      <Text style={styles.title} numberOfLines={1} accessibilityRole="header">
        {title}
      </Text>
      <View style={styles.right}>{right}</View>
    </View>
  );
}

const styles = StyleSheet.create({
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: theme.space(2),
    paddingVertical: theme.space(1),
    gap: theme.space(1),
    minHeight: 60,
  },
  title: { flex: 1, color: theme.colors.text, fontSize: 17, fontWeight: '700', letterSpacing: -0.2, textAlign: 'center' },
  right: { minWidth: 44, alignItems: 'flex-end' },
});
