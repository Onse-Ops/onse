import { describe, expect, it } from 'vite-plus/test';
import { todayLocal } from './intl';

describe('todayLocal', () => {
    it('uses the local calendar day, not the UTC one', () => {
        // 00:30 local time on 1 March — in UTC+2 this is still 28 Feb.
        const justAfterMidnight = new Date(2026, 2, 1, 0, 30);

        expect(todayLocal(justAfterMidnight)).toBe('2026-03-01');
    });
});
