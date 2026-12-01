import type {
    Comment,
    IssueDetail,
    IssuePage,
    IssuePayload,
    Label,
    Member,
    Project,
    Template,
} from './types.js';

/** Columns padded to the widest cell; the last column is never padded. */
export function table(rows: string[][]): string {
    const widths: number[] = [];

    for (const row of rows) {
        row.forEach((cell, index) => {
            widths[index] = Math.max(widths[index] ?? 0, cell.length);
        });
    }

    return rows
        .map((row) =>
            row
                .map((cell, index) =>
                    index === row.length - 1
                        ? cell
                        : cell.padEnd(widths[index]!),
                )
                .join('  '),
        )
        .map((line) => `${line}\n`)
        .join('');
}

const dash = (value: string | null | undefined): string =>
    value === null || value === undefined || value === '' ? '-' : value;

const list = (values: readonly string[]): string => dash(values.join(','));

export function projects(items: Project[]): string {
    if (items.length === 0) {
        return 'No projects found.\n';
    }

    return table(items.map((project) => [project.key, project.name]));
}

export function templates(items: Template[]): string {
    if (items.length === 0) {
        return 'No templates found. Create one in the tracker (Settings, Templates) first.\n';
    }

    return table(
        items.map((template) => [
            template.name,
            dash(template.type),
            dash(template.priority),
            list(template.labels),
        ]),
    );
}

export function labels(items: Label[]): string {
    if (items.length === 0) {
        return 'No labels found. Create some in the tracker (Settings, Labels) first.\n';
    }

    return table(items.map((label) => [label.name, dash(label.color)]));
}

export function members(items: Member[]): string {
    if (items.length === 0) {
        return 'No members found for that project.\n';
    }

    return table(items.map((member) => [member.email, dash(member.name)]));
}

export function issues(page: IssuePage): string {
    if (page.data.length === 0) {
        return 'No issues matched.\n';
    }

    return table(
        page.data.map((issue) => [
            issue.identifier,
            issue.status,
            issue.type,
            dash(issue.priority),
            dash(issue.assignee),
            list(issue.labels),
            issue.title,
        ]),
    );
}

export function moreAvailable(page: IssuePage): string | null {
    const shown = page.data.length;

    if (page.meta.total <= shown) {
        return null;
    }

    return `${shown} of ${page.meta.total} (page ${page.meta.current_page} of ${page.meta.last_page}). Use --page / --per-page for the rest.\n`;
}

export function issue(detail: IssueDetail): string {
    const state =
        detail.workflow_state === null
            ? detail.status
            : `${detail.workflow_state.name} (${detail.status})`;
    const archived =
        detail.archived_at === null
            ? []
            : [
                  `Archived: ${detail.archived_at}${detail.archive_reason ? ` (${detail.archive_reason})` : ''}`,
              ];
    const lines = [
        `${detail.identifier}  ${detail.title}`,
        `Status:   ${state}`,
        `Type:     ${detail.type}`,
        `Priority: ${dash(detail.priority)}`,
        `Labels:   ${dash(detail.labels.join(', '))}`,
        `Assignee: ${dash(detail.assignee)}`,
        `Owner:    ${dash(detail.owner)}`,
        `Parent:   ${dash(detail.parent)}`,
        `Branch:   ${detail.branch_name}`,
        `URL:      ${detail.url}`,
        ...archived,
    ];
    const description = detail.description?.trim()
        ? `\n${detail.description.trimEnd()}\n`
        : '';

    return `${lines.join('\n')}\n${description}`;
}

export function created(payload: IssuePayload, attachments: string[]): string {
    const lines = [
        `Created ${payload.identifier}: ${payload.title}`,
        `URL:    ${payload.url}`,
        `Branch: ${payload.branch_name}`,
    ];

    if (payload.parent) {
        lines.push(`Parent: ${payload.parent}`);
    }

    if (payload.assignee) {
        lines.push(`Assignee: ${payload.assignee}`);
    }

    if (attachments.length > 0) {
        lines.push(`Attached: ${attachments.join(', ')}`);
    }

    return `${lines.join('\n')}\n`;
}

export function comments(items: Comment[]): string {
    if (items.length === 0) {
        return 'No comments.\n';
    }

    return items
        .map((comment) => {
            const body = comment.body
                .split('\n')
                .map((line) => `  ${line}`)
                .join('\n');

            return `${comment.createdAt}  ${dash(comment.user)}\n${body}\n`;
        })
        .join('');
}
