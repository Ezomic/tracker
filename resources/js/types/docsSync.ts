export interface DocsSyncSettings {
    enabled: boolean;
    repository: string;
    folder: string;
}

export type DocsSyncStatus = 'succeeded' | 'partial' | 'failed';

export interface DocsSyncSkippedFile {
    path: string;
    reason: 'too_large' | 'not_utf8' | 'binary';
}

export interface DocsSyncRun {
    status: DocsSyncStatus;
    error: string | null;
    finishedAt: string;
    succeededAt: string | null;
    imported: number;
    updated: number;
    archived: number;
    skipped: DocsSyncSkippedFile[];
}
