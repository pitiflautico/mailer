import { describe, expect, it } from 'vitest';
import { formatBytes, formatListDate, formatRelative } from '@/lib/dates';

// Local-time constructors keep the tests independent of the machine's timezone.
const now = new Date(2026, 10, 27, 15, 30); // 27 Nov 2026, 15:30

describe('formatListDate (Gmail style)', () => {
    it('shows the time for today', () => {
        expect(formatListDate(new Date(2026, 10, 27, 9, 5).toISOString(), now)).toBe('09:05');
    });

    it('shows "27 nov" for earlier dates of this year', () => {
        expect(formatListDate(new Date(2026, 10, 3, 9, 5).toISOString(), now)).toBe('3 nov');
        expect(formatListDate(new Date(2026, 0, 31, 23, 0).toISOString(), now)).toBe('31 ene');
    });

    it('shows "27/11/25" for other years', () => {
        expect(formatListDate(new Date(2025, 10, 27, 9, 5).toISOString(), now)).toBe('27/11/25');
        expect(formatListDate(new Date(2024, 2, 4, 9, 5).toISOString(), now)).toBe('04/03/24');
    });

    it('treats yesterday as a plain date, not a time', () => {
        expect(formatListDate(new Date(2026, 10, 26, 23, 59).toISOString(), now)).toBe('26 nov');
    });

    it('handles null and invalid input', () => {
        expect(formatListDate(null, now)).toBe('');
        expect(formatListDate('not a date', now)).toBe('');
    });
});

describe('formatRelative / formatBytes', () => {
    it('formats relative times', () => {
        expect(formatRelative(new Date(2026, 10, 27, 15, 25), now)).toBe('hace 5 min');
        expect(formatRelative(new Date(2026, 10, 27, 12, 30), now)).toBe('hace 3 h');
        expect(formatRelative(new Date(2026, 10, 25, 15, 30), now)).toBe('hace 2 días');
    });

    it('formats sizes', () => {
        expect(formatBytes(512)).toBe('512 B');
        expect(formatBytes(2048)).toBe('2 KB');
        expect(formatBytes(3 * 1024 * 1024)).toBe('3.0 MB');
    });
});
