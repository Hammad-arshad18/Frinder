import { router } from 'expo-router';
import React from 'react';
import { StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Button, EmptyState } from '../components/ui';
import { theme } from '../theme';

export default function NotFoundScreen() {
  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.center}>
        <EmptyState
          icon="compass"
          color={theme.colors.lilac}
          title="Nothing here"
          message="That link doesn't lead anywhere in Frinder."
          action={<Button label="Go home" onPress={() => router.replace('/')} />}
        />
      </View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: theme.colors.bg },
  center: { flex: 1, justifyContent: 'center' },
});
