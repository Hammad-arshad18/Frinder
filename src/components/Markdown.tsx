import React from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { theme } from '../theme';

/** Tiny renderer for the legal docs: ## headings, > notes, - bullets and **bold**. */
export function Markdown({ source }: { source: string }) {
  const blocks = source.split(/\n{2,}/);

  return (
    <View style={styles.root}>
      {blocks.map((block, i) => {
        const trimmed = block.trim();
        if (trimmed.startsWith('## ')) {
          return (
            <Text key={i} style={styles.h2} accessibilityRole="header">
              {trimmed.slice(3)}
            </Text>
          );
        }
        if (trimmed.startsWith('> ')) {
          return (
            <View key={i} style={styles.note}>
              <Inline text={trimmed.slice(2)} style={styles.noteText} />
            </View>
          );
        }
        if (trimmed.split('\n').every((line) => line.startsWith('- '))) {
          return (
            <View key={i} style={styles.list}>
              {trimmed.split('\n').map((line, j) => (
                <View key={j} style={styles.bulletRow}>
                  <Text style={styles.bullet}>•</Text>
                  <Inline text={line.slice(2)} style={styles.p} />
                </View>
              ))}
            </View>
          );
        }
        return <Inline key={i} text={trimmed.replace(/\n/g, ' ')} style={styles.p} />;
      })}
    </View>
  );
}

function Inline({ text, style }: { text: string; style: object }) {
  const parts = text.split(/(\*\*[^*]+\*\*)/g);
  return (
    <Text style={[style, styles.flex]}>
      {parts.map((part, i) =>
        part.startsWith('**') && part.endsWith('**') ? (
          <Text key={i} style={styles.bold}>
            {part.slice(2, -2)}
          </Text>
        ) : (
          part
        ),
      )}
    </Text>
  );
}

const styles = StyleSheet.create({
  root: { gap: theme.space(1.5) },
  flex: { flexShrink: 1 },
  h2: { color: theme.colors.text, fontFamily: theme.fonts.display, fontSize: theme.font.xl, lineHeight: 25, letterSpacing: -0.2, marginTop: theme.space(2) },
  p: { color: theme.colors.muted, fontSize: theme.font.md, lineHeight: 25 },
  bold: { color: theme.colors.text, fontWeight: '700' },
  note: {
    backgroundColor: theme.colors.goldSoft,
    borderRadius: theme.radius.md,
    paddingHorizontal: theme.space(1.75),
    paddingVertical: theme.space(1.5),
  },
  noteText: { color: theme.colors.text, fontSize: theme.font.sm, lineHeight: 21 },
  list: { gap: theme.space(0.75) },
  bulletRow: { flexDirection: 'row', gap: theme.space(1) },
  bullet: { color: theme.colors.accent, fontSize: theme.font.md, lineHeight: 25 },
});
