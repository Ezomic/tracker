import { ApiError, TrackerError, UsageError } from './errors.js';
import {
    clearable,
    identifier,
    labelNames,
    optionalText,
    projectKey,
    requiredText,
} from './inputs.js';
import type { Status } from './inputs.js';
import type {
    ArchiveResult,
    Attachment,
    Comment,
    IssueChanges,
    IssueDetail,
    IssueFilters,
    IssuePage,
    IssuePayload,
    Label,
    Member,
    NewIssue,
    Project,
    Template,
} from './types.js';

export interface ClientOptions {
    baseUrl: string;
    token: string;
    fetch?: typeof globalThis.fetch;
}

interface RequestOptions {
    /** Finishes "Not allowed to ..." and "Could not ...", e.g. "archive TRACK-5". */
    action: string;
    query?: Record<string, string | number | undefined>;
    json?: unknown;
    form?: FormData;
}

type Method = 'GET' | 'POST' | 'PATCH' | 'DELETE';

/**
 * The one way this package talks to the tracker. Every input is normalised and
 * checked here, so the CLI and the MCP server cannot drift apart.
 */
export class TrackerClient {
    private readonly baseUrl: string;
    private readonly token: string;
    private readonly fetch: typeof globalThis.fetch;

    constructor(options: ClientOptions) {
        this.baseUrl = options.baseUrl;
        this.token = options.token;
        this.fetch = options.fetch ?? globalThis.fetch;
    }

    async listProjects(): Promise<Project[]> {
        return this.request('GET', ['projects'], { action: 'list projects' });
    }

    async listTemplates(project?: string): Promise<Template[]> {
        return this.request('GET', ['templates'], {
            action: 'list templates',
            query: { project: optionalAs(project, projectKey) },
        });
    }

    async listLabels(project?: string): Promise<Label[]> {
        return this.request('GET', ['labels'], {
            action: 'list labels',
            query: { project: optionalAs(project, projectKey) },
        });
    }

    async listMembers(project: string): Promise<Member[]> {
        const key = projectKey(project);

        return this.request('GET', ['members'], {
            action: `list the members of ${key}`,
            query: { project: key },
        });
    }

    async listIssues(filters: IssueFilters = {}): Promise<IssuePage> {
        return this.request('GET', ['issues'], {
            action: 'list issues',
            query: {
                project: optionalAs(filters.project, projectKey),
                search: optionalText(filters.search),
                status: filters.status,
                type: filters.type,
                priority: filters.priority,
                label: optionalText(filters.label),
                assignee: optionalText(filters.assignee),
                parent: optionalAs(filters.parent, identifier),
                source: optionalText(filters.source),
                archived: filters.archived,
                page: filters.page,
                per_page: filters.perPage,
            },
        });
    }

    async getIssue(id: string): Promise<IssueDetail> {
        const issue = identifier(id);

        return this.request('GET', ['issues', issue], {
            action: `show ${issue}`,
        });
    }

    async createIssue(input: NewIssue): Promise<IssuePayload> {
        const project = projectKey(input.project);
        const source = optionalText(input.source);
        const externalRef = optionalText(input.externalRef);

        if ((source === undefined) !== (externalRef === undefined)) {
            throw new UsageError(
                'A source and an external ref must be given together.',
            );
        }

        const labels =
            input.labels === undefined ? [] : labelNames(input.labels);
        const assignee = optionalText(input.assignee);
        const parent = optionalAs(input.parent, identifier);

        return this.request('POST', ['issues'], {
            action: `create an issue in ${project}`,
            json: {
                project,
                title: requiredText(input.title, 'title'),
                template: requiredText(input.template, 'template'),
                type: input.type ?? 'feature',
                ...(input.priority !== undefined && {
                    priority: input.priority,
                }),
                ...(labels.length > 0 && { labels }),
                ...(assignee !== undefined && { assignee }),
                ...(parent !== undefined && { parent }),
                ...(optionalText(input.description) !== undefined && {
                    description: input.description,
                }),
                ...(source !== undefined && {
                    source,
                    external_ref: externalRef,
                }),
            },
        });
    }

    async updateIssue(id: string, changes: IssueChanges): Promise<IssueDetail> {
        const issue = identifier(id);
        const body = this.changesBody(changes);

        if (changes.appendDescription !== undefined) {
            const addition = requiredText(
                changes.appendDescription,
                'text to append',
            );
            const current = (await this.getIssue(issue)).description ?? '';

            body.description =
                current.trim() === '' ? addition : `${current}\n\n${addition}`;
        }

        if (
            Object.keys(body).length === 0 &&
            changes.appendDescription === undefined
        ) {
            throw new UsageError(
                'Nothing to change: give a title, type, priority, labels, assignee, parent or description.',
            );
        }

        return this.request('PATCH', ['issues', issue], {
            action: `edit ${issue}`,
            json: body,
        });
    }

    async setStatus(id: string, status: Status): Promise<IssuePayload> {
        const issue = identifier(id);

        return this.request('PATCH', ['issues', issue, 'status'], {
            action: `change the status of ${issue}`,
            json: { status },
        });
    }

    async listComments(id: string): Promise<Comment[]> {
        const issue = identifier(id);

        return this.request('GET', ['issues', issue, 'comments'], {
            action: `list the comments on ${issue}`,
        });
    }

    async addComment(id: string, body: string): Promise<Comment> {
        const issue = identifier(id);

        return this.request('POST', ['issues', issue, 'comments'], {
            action: `comment on ${issue}`,
            json: { body: requiredText(body, 'comment') },
        });
    }

    async uploadAttachment(
        id: string,
        name: string,
        data: Blob,
    ): Promise<Attachment> {
        const issue = identifier(id);
        const form = new FormData();
        form.append('file', data, name);

        return this.request('POST', ['issues', issue, 'attachments'], {
            action: `attach ${name} to ${issue}`,
            form,
        });
    }

    async archiveIssue(id: string, reason?: string): Promise<ArchiveResult> {
        const issue = identifier(id);
        const why = optionalText(reason);

        return this.request('DELETE', ['issues', issue], {
            action: `archive ${issue}`,
            json: why === undefined ? undefined : { reason: why },
        });
    }

    async unarchiveIssue(id: string): Promise<ArchiveResult> {
        const issue = identifier(id);

        return this.request('POST', ['issues', issue, 'restore'], {
            action: `unarchive ${issue}`,
        });
    }

    private changesBody(changes: IssueChanges): Record<string, unknown> {
        if (
            changes.description !== undefined &&
            changes.appendDescription !== undefined
        ) {
            throw new UsageError(
                'Give either a new description or text to append, not both.',
            );
        }

        const body: Record<string, unknown> = {};

        if (changes.title !== undefined) {
            body.title = requiredText(changes.title, 'title');
        }

        if (changes.type !== undefined) {
            body.type = changes.type;
        }

        if (changes.priority !== undefined) {
            body.priority = changes.priority;
        }

        if (changes.labels !== undefined) {
            body.labels = labelNames(changes.labels);
        }

        if (changes.assignee !== undefined) {
            body.assignee = clearable(changes.assignee);
        }

        if (changes.parent !== undefined) {
            const parent = clearable(changes.parent);
            body.parent =
                parent === null || parent === undefined
                    ? null
                    : identifier(parent);
        }

        if (changes.description !== undefined) {
            body.description = changes.description;
        }

        return body;
    }

    private async request<T>(
        method: Method,
        path: string[],
        options: RequestOptions,
    ): Promise<T> {
        const url = this.url(path, options.query);
        const headers: Record<string, string> = {
            Accept: 'application/json',
            Authorization: `Bearer ${this.token}`,
        };
        let body: string | FormData | undefined;

        if (options.form !== undefined) {
            body = options.form;
        } else if (options.json !== undefined) {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(options.json);
        }

        let response: Response;

        try {
            // Never follow a redirect: fetch would resend the Authorization
            // header to wherever the Location points.
            response = await this.fetch(url, {
                method,
                headers,
                body,
                redirect: 'manual',
            });
        } catch (error) {
            throw new TrackerError(
                `Could not reach the tracker at ${this.baseUrl}: ${describe(error)}`,
            );
        }

        const payload = await readJson(response);

        if (response.status >= 300 && response.status < 400) {
            throw new TrackerError(
                `The tracker answered with a redirect to ${response.headers.get('Location') ?? 'another address'}. ` +
                    `Not following it, so the token is only ever sent to ${this.baseUrl}. Point TRACKER_URL at the final address.`,
            );
        }

        if (!response.ok) {
            throw failure(response, payload, options.action);
        }

        // Every endpoint this client calls answers with a body; an empty one
        // means something in between swallowed it.
        if (payload === null) {
            throw new TrackerError(
                `The tracker gave an empty answer to ${options.action} (HTTP ${response.status}).`,
            );
        }

        return payload as T;
    }

    private url(path: string[], query: RequestOptions['query'] = {}): URL {
        const base = new URL(this.baseUrl);
        const url = new URL(
            `${base.pathname.replace(/\/$/, '')}/api/${path.map(encodeURIComponent).join('/')}`,
            base.origin,
        );

        for (const [key, value] of Object.entries(query)) {
            if (value !== undefined) {
                url.searchParams.set(key, String(value));
            }
        }

        if (url.origin !== base.origin) {
            throw new TrackerError(
                `Refusing to send the token to ${url.origin}.`,
            );
        }

        return url;
    }
}

async function readJson(response: Response): Promise<unknown> {
    const text = await response.text();

    if (text === '') {
        return null;
    }

    try {
        return JSON.parse(text);
    } catch {
        if (response.ok) {
            throw new TrackerError(
                `The tracker answered with something other than JSON (HTTP ${response.status}). Is TRACKER_URL the tracker itself?`,
            );
        }

        return null;
    }
}

function failure(
    response: Response,
    payload: unknown,
    action: string,
): ApiError {
    const status = response.status;
    const body = (payload ?? {}) as { message?: unknown; errors?: unknown };
    const message =
        typeof body.message === 'string' && body.message !== ''
            ? body.message
            : response.statusText || `HTTP ${status}`;

    switch (status) {
        case 401:
            return new ApiError(
                'The tracker token was rejected (HTTP 401). Check TRACKER_TOKEN or ~/.config/tracker/credentials.',
                status,
            );
        case 403:
            return new ApiError(`Not allowed to ${action}: ${message}`, status);
        case 404:
            return new ApiError(
                `Could not ${action}: it does not exist, or this token cannot see it.`,
                status,
            );
        case 422:
            return new ApiError(
                `The tracker rejected the input to ${action}:${validationLines(body.errors, message)}`,
                status,
            );
        case 429: {
            const wait = response.headers.get('Retry-After');

            return new ApiError(
                `Rate limited while trying to ${action}; try again in ${wait ?? 'a few'} seconds.`,
                status,
            );
        }
        default:
            return new ApiError(
                `The tracker failed to ${action} (HTTP ${status}): ${message}`,
                status,
            );
    }
}

/** Blank means absent here; only an edit treats blank as "clear it". */
function optionalAs(
    value: string | undefined,
    normalise: (value: string) => string,
): string | undefined {
    const given = optionalText(value);

    return given === undefined ? undefined : normalise(given);
}

function validationLines(errors: unknown, fallback: string): string {
    if (typeof errors !== 'object' || errors === null) {
        return ` ${fallback}`;
    }

    return Object.entries(errors)
        .map(
            ([field, problems]) =>
                `\n  ${field}: ${Array.isArray(problems) ? problems.join('; ') : String(problems)}`,
        )
        .join('');
}

function describe(error: unknown): string {
    if (!(error instanceof Error)) {
        return String(error);
    }

    const cause =
        error.cause instanceof Error ? ` (${error.cause.message})` : '';

    return `${error.message}${cause}`;
}
