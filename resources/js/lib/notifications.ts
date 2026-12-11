const keys: Record<string, string> = {
    issue_assigned: 'notifications.assigned',
    comment_mention: 'notifications.mentioned',
    issue_commented: 'notifications.commented',
    issue_status_changed: 'notifications.statusChanged',
    azure_conflict: 'notifications.azureConflict',
};

/**
 * The message for a notification's type. A type the page does not know yet
 * (the server added one) reads as a plain update instead of breaking the
 * whole list.
 */
export function notificationKey(type: string): string {
    return keys[type] ?? 'notifications.updated';
}
