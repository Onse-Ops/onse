import { describe, expect, it } from 'vite-plus/test';
import { formatDate, todayLocal } from './intl';

describe('todayLocal', () => {
    it('uses the local calendar day, not the UTC one', () => {
        // 00:30 local time on 1 March — in UTC+2 this is still 28 Feb.
        const justAfterMidnight = new Date(2026, 2, 1, 0, 30);

        expect(todayLocal(justAfterMidnight)).toBe('2026-03-01');
    });
});

describe('formatDate', () => {
    it('formats a date-only string without shifting the day', () => {
        expect(formatDate('2026-11-05', 'en')).toBe('5 Nov 2026');
    });

    it('accepts a timestamp (uses the day as written)', () => {
        expect(formatDate('2026-11-05T23:30:00+00:00', 'en')).toBe(
            '5 Nov 2026',
        );
    });

    it('never throws on bad input', () => {
        expect(formatDate('not a date', 'en')).toBe('not a date');
        expect(formatDate(null, 'en')).toBe('—');
    });
});
