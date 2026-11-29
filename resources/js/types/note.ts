export interface NoteProject {
    key: string;
    name: string;
}

export interface NoteSummary {
    id: number;
    title: string;
    author: string | null;
    synced: boolean;
    updatedAt: string;
}

export interface BoardNote {
    id: number;
    title: string;
    projectKey: string;
    projectName: string;
    synced: boolean;
    updatedAt: string;
}

/** The repository file a synced note mirrors. */
export interface NoteSource {
    path: string;
    url: string;
}

export interface NoteDetail {
    id: number;
    title: string;
    body: string;
    author: string | null;
    source: NoteSource | null;
    createdAt: string;
    updatedAt: string;
}
