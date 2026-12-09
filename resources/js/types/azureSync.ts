export interface AzureSyncSettings {
    enabled: boolean;
    push_enabled: boolean;
    push_status_only: boolean;
    organization: string;
    azure_project: string;
    boards: string[];
    default_board: string | null;
}

export interface AzureBoard {
    team: string;
    area: string;
}

export interface AzureSyncRun {
    status: 'succeeded' | 'failed';
    error: string | null;
    finishedAt: string;
    succeededAt: string | null;
    imported: number;
    updated: number;
    archived: number;
}
