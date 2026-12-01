import React from 'react';
import { KeyboardAvoidingView, ScrollView, StyleSheet, View, type ViewStyle } from 'react-native';
import { SafeAreaView, type Edge } from 'react-native-safe-area-context';
import { theme } from '../theme';

/**
 * Safe-area screen with optional keyboard-aware scrolling body.
 *
 * The keyboard padding is needed on Android as much as on iOS: the app draws edge-to-edge,
 * so the window is no longer resized for the keyboard and anything without it stays underneath.
 */
export function Screen({
  children,
  scroll,
  header,
  footer,
  edges = ['top', 'bottom'],
  contentStyle,
}: {
  children: React.ReactNode;
  scroll?: boolean;
  header?: React.ReactNode;
  footer?: React.ReactNode;
  edges?: Edge[];
  contentStyle?: ViewStyle;
}) {
  return (
    <SafeAreaView style={styles.safe} edges={edges}>
      <KeyboardAvoidingView style={styles.flex} behavior="padding">
        {header}
        {scroll ? (
          <ScrollView
            style={styles.flex}
            contentContainerStyle={[styles.content, contentStyle]}
            keyboardShouldPersistTaps="handled"
            showsVerticalScrollIndicator={false}
          >
            {children}
          </ScrollView>
        ) : (
          <View style={[styles.flex, contentStyle]}>{children}</View>
        )}
        {footer ? <View style={styles.footer}>{footer}</View> : null}
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  flex: { flex: 1 },
  content: { padding: theme.space(3), paddingBottom: theme.space(6), flexGrow: 1 },
  footer: {
    paddingHorizontal: theme.space(3),
    paddingTop: theme.space(1.5),
    paddingBottom: theme.space(1.5),
    backgroundColor: theme.colors.bg,
  },
});
