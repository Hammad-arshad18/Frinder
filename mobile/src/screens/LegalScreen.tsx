import { useLocalSearchParams } from 'expo-router';
import React, { useCallback, useEffect, useState } from 'react';
import { StyleSheet, Text } from 'react-native';
import { endpoints } from '../api/endpoints';
import type { LegalDoc } from '../api/types';
import { Header } from '../components/Header';
import { Markdown } from '../components/Markdown';
import { Screen } from '../components/Screen';
import { ErrorState, Loading } from '../components/ui';
import { display, theme } from '../theme';
import { errorMessage } from '../utils/errors';

export default function LegalScreen() {
  const { doc } = useLocalSearchParams<{ doc: string }>();
  const [content, setContent] = useState<LegalDoc | null>(null);
  const [error, setError] = useState<string | null>(null);

  const fetchDoc = useCallback(() => {
    endpoints
      .legal(doc)
      .then((d) => {
        setContent(d);
        setError(null);
      })
      .catch((e) => setError(errorMessage(e)));
  }, [doc]);

  useEffect(() => {
    fetchDoc();
  }, [fetchDoc]);

  const load = () => {
    setError(null);
    fetchDoc();
  };

  return (
    <Screen scroll={!!content} header={<Header title={content?.title ?? ''} backIcon="close" />}>
      {error ? (
        <ErrorState message={error} onRetry={load} />
      ) : !content ? (
        <Loading />
      ) : (
        <>
          <Text style={styles.title} accessibilityRole="header">
            {content.title}
          </Text>
          <Text style={styles.version}>Version {content.version}</Text>
          <Markdown source={content.body} />
        </>
      )}
    </Screen>
  );
}

const styles = StyleSheet.create({
  title: { color: theme.colors.text, ...display.title },
  version: { color: theme.colors.faint, fontSize: theme.font.xs, marginTop: 4, marginBottom: theme.space(2) },
});
