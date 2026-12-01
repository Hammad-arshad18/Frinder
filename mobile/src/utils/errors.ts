import { ApiError } from '../api/client';

export function errorMessage(error: unknown): string {
  if (error instanceof ApiError) return error.firstMessage;
  if (error instanceof Error) return error.message;
  return 'Something went wrong. Please try again.';
}

/** Validation message for one field, if the server sent one. */
export function fieldError(error: unknown, field: string): string | undefined {
  return error instanceof ApiError ? error.field(field) : undefined;
}
