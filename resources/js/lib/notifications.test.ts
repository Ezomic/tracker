import { describe, expect, it } from 'vitest';
import { notificationKey } from './notifications';

describe('notificationKey', () => {
    it('has a message for every type the server sends', () => {
        expect(notificationKey('issue_assigned')).toBe(
            'notifications.assigned',
        );
        expect(notificationKey('comment_mention')).toBe(
            'notifications.mentioned',
        );
        expect(notificationKey('issue_commented')).toBe(
            'notifications.commented',
        );
        expect(notificationKey('issue_status_changed')).toBe(
            'notifications.statusChanged',
        );
        expect(notificationKey('azure_conflict')).toBe(
            'notifications.azureConflict',
        );
    });

    it('falls back to a plain update for a type it does not know', () => {
        expect(notificationKey('something_new')).toBe('notifications.updated');
    });
});
