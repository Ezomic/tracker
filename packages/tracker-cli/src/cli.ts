import { parseArgs } from 'node:util';
import type { ParseArgsOptionsConfig } from 'node:util';
import { checkAttachments, uploadFiles } from './attachments.js';
import { TrackerClient } from './client.js';
import { loadSettings } from './config.js';
import { TrackerError, UsageError } from './errors.js';
import * as format from './format.js';
import {
    ARCHIVED_MODES,
    PRIORITIES,
    STATUSES,
    TYPES,
    choice,
    identifier,
    positiveInteger,
    splitList,
} from './inputs.js';
import { serveStdio } from './mcp.js';
import type { IssueChanges } from './types.js';

export interface CliDeps {
    env: Record<string, string | undefined>;
    home: string;
    fetch?: typeof globalThis.fetch;
    stdout: (text: string) => void;
    stderr: (text: string) => void;
}

type Values = Record<string, string | boolean | string[] | undefined>;

interface Context {
    values: Values;
    positionals: string[];
    client: () => TrackerClient;
    /** Human text by default, the raw API answer with --json. */
    print: (human: string, raw: unknown) => void;
    note: (text: string) => void;
}

interface Command {
    usage: string;
    options?: ParseArgsOptionsConfig;
    positionals?: [min: number, max: number];
    run: (context: Context) => Promise<void>;
}

const text = { type: 'string' } as const;

const issueFilterOptions: ParseArgsOptionsConfig = {
    project: text,
    search: text,
    status: text,
    type: text,
    priority: text,
    label: text,
    assignee: text,
    parent: text,
    source: text,
    archived: text,
    page: text,
    'per-page': text,
};

const COMMANDS: Record<string, Command> = {
    projects: {
        usage: 'tracker projects',
        run: async ({ client, print }) => {
            const result = await client().listProjects();
            print(format.projects(result), result);
        },
    },
    templates: {
        usage: 'tracker templates [--project KEY]',
        options: { project: text },
        run: async ({ client, print, values }) => {
            const result = await client().listTemplates(str(values, 'project'));
            print(format.templates(result), result);
        },
    },
    labels: {
        usage: 'tracker labels [--project KEY]',
        options: { project: text },
        run: async ({ client, print, values }) => {
            const result = await client().listLabels(str(values, 'project'));
            print(format.labels(result), result);
        },
    },
    members: {
        usage: 'tracker members --project KEY',
        options: { project: text },
        run: async ({ client, print, values }) => {
            const project = str(values, 'project');

            if (project === undefined) {
                throw new UsageError('tracker members needs --project KEY.');
            }

            const result = await client().listMembers(project);
            print(format.members(result), result);
        },
    },
    issues: {
        usage:
            'tracker issues [--project KEY] [--search TEXT] [--status S] [--type T] [--priority P]\n' +
            '               [--label NAME] [--assignee EMAIL|none] [--parent ID] [--source APP]\n' +
            '               [--archived exclude|include|only] [--page N] [--per-page N]',
        options: issueFilterOptions,
        run: async ({ client, print, note, values }) => {
            const page = await client().listIssues(issueFilters(values));
            print(format.issues(page), page);
            const more = format.moreAvailable(page);

            if (more !== null) {
                note(more);
            }
        },
    },
    show: {
        usage: 'tracker show ID',
        positionals: [1, 1],
        run: async ({ client, print, positionals }) => {
            const result = await client().getIssue(positionals[0]!);
            print(format.issue(result), result);
        },
    },
    create: {
        usage:
            'tracker create --project KEY --title TEXT --template NAME [--type feature|fix]\n' +
            '               [--priority P] [--labels a,b] [--assignee EMAIL] [--parent ID]\n' +
            '               [--description TEXT] [--source APP --external-ref REF] [--attach PATH]...',
        options: {
            project: text,
            title: text,
            template: text,
            type: text,
            priority: text,
            labels: text,
            assignee: text,
            parent: text,
            description: text,
            source: text,
            'external-ref': text,
            attach: { type: 'string', multiple: true },
        },
        run: async ({ client, print, values }) => {
            const missing = ['project', 'title', 'template'].filter(
                (name) => str(values, name) === undefined,
            );

            if (missing.length > 0) {
                throw new UsageError(
                    `Missing ${missing.map((name) => `--${name}`).join(', ')}. Run tracker create --help.`,
                );
            }

            const files = await checkAttachments(strings(values, 'attach'));
            const type = str(values, 'type');
            const priority = str(values, 'priority');
            const labels = str(values, 'labels');
            const tracker = client();
            const payload = await tracker.createIssue({
                project: str(values, 'project')!,
                title: str(values, 'title')!,
                template: str(values, 'template')!,
                type:
                    type === undefined
                        ? undefined
                        : choice(type, TYPES, 'type'),
                priority:
                    priority === undefined
                        ? undefined
                        : choice(priority, PRIORITIES, 'priority'),
                labels: labels === undefined ? undefined : splitList(labels),
                assignee: str(values, 'assignee'),
                parent: str(values, 'parent'),
                description: str(values, 'description'),
                source: str(values, 'source'),
                externalRef: str(values, 'external-ref'),
            });
            let attached: string[];

            try {
                attached = await uploadFiles(
                    tracker,
                    payload.identifier,
                    files,
                );
            } catch (error) {
                // The issue exists now. Saying so keeps a retry from filing it twice.
                print(format.created(payload, []), payload);

                throw error instanceof TrackerError
                    ? new TrackerError(
                          `${payload.identifier} was created, but attaching failed: ${error.message}`,
                      )
                    : error;
            }

            print(
                format.created(payload, attached),
                attached.length > 0
                    ? { ...payload, attachments: attached }
                    : payload,
            );
        },
    },
    status: {
        usage: `tracker status ID ${STATUSES.join('|')}`,
        positionals: [2, 2],
        run: async ({ client, print, positionals }) => {
            const issue = identifier(positionals[0]!);
            const status = choice(positionals[1]!, STATUSES, 'status');
            const result = await client().setStatus(issue, status);
            print(`${issue} is now ${status}.\n`, result);
        },
    },
    edit: {
        usage:
            'tracker edit ID [--title TEXT] [--type T] [--priority P] [--labels a,b] [--assignee EMAIL|""]\n' +
            '                [--parent ID|""] [--description TEXT | --append-description TEXT]',
        positionals: [1, 1],
        options: {
            title: text,
            type: text,
            priority: text,
            labels: text,
            assignee: text,
            parent: text,
            description: text,
            'append-description': text,
        },
        run: async ({ client, print, values, positionals }) => {
            const issue = identifier(positionals[0]!);
            const changes = issueChanges(values);
            const result = await client().updateIssue(issue, changes);
            const fields = Object.keys(changes)
                .map((field) =>
                    field === 'appendDescription' ? 'description' : field,
                )
                .sort();
            print(`Updated ${issue}: ${fields.join(', ')}.\n`, result);
        },
    },
    comment: {
        usage: 'tracker comment ID TEXT',
        positionals: [2, 2],
        run: async ({ client, print, positionals }) => {
            const issue = identifier(positionals[0]!);
            const result = await client().addComment(issue, positionals[1]!);
            print(`Commented on ${issue} (comment ${result.id}).\n`, result);
        },
    },
    comments: {
        usage: 'tracker comments ID',
        positionals: [1, 1],
        run: async ({ client, print, positionals }) => {
            const result = await client().listComments(positionals[0]!);
            print(format.comments(result), result);
        },
    },
    attach: {
        usage: 'tracker attach ID PATH...',
        positionals: [2, Infinity],
        run: async ({ client, print, positionals }) => {
            const [id, ...paths] = positionals;
            const issue = identifier(id!);
            const files = await checkAttachments(paths);
            const names = await uploadFiles(client(), issue, files);
            print(`Attached to ${issue}: ${names.join(', ')}\n`, {
                identifier: issue,
                attachments: names,
            });
        },
    },
    archive: {
        usage: 'tracker archive ID [--reason TEXT]',
        positionals: [1, 1],
        options: { reason: text },
        run: async ({ client, print, values, positionals }) => {
            const issue = identifier(positionals[0]!);
            const result = await client().archiveIssue(
                issue,
                str(values, 'reason'),
            );
            const why = result.archive_reason
                ? ` (${result.archive_reason})`
                : '';
            print(`Archived ${issue}${why}.\n`, result);
        },
    },
    unarchive: {
        usage: 'tracker unarchive ID',
        positionals: [1, 1],
        run: async ({ client, print, positionals }) => {
            const issue = identifier(positionals[0]!);
            const result = await client().unarchiveIssue(issue);
            print(`Restored ${issue}.\n`, result);
        },
    },
    mcp: {
        usage: 'tracker mcp    (runs the MCP server on stdio)',
        run: async ({ client }) => {
            await serveStdio(client());
        },
    },
};

const HELP = `Command line client for the Tracker API.

Usage:
${Object.values(COMMANDS)
    .map((command) => `  ${command.usage.replace(/\n/g, '\n  ')}`)
    .join('\n')}

Every command takes --json to print the API's answer as JSON, and --help.
Statuses: ${STATUSES.join(', ')}. Priorities: ${PRIORITIES.join(', ')}. Types: ${TYPES.join(', ')}.
Auth: TRACKER_TOKEN and TRACKER_URL, or token= and url= lines in ~/.config/tracker/credentials.
`;

export async function runCli(argv: string[], deps: CliDeps): Promise<number> {
    const [name, ...rest] = argv;

    if (
        name === undefined ||
        name === '--help' ||
        name === '-h' ||
        name === 'help'
    ) {
        deps.stdout(HELP);

        return 0;
    }

    try {
        const command = COMMANDS[name];

        if (command === undefined) {
            throw new UsageError(
                `Unknown command "${name}". Run tracker --help.`,
            );
        }

        const { values, positionals } = parse(command, rest);

        if (values.help === true) {
            deps.stdout(`Usage: ${command.usage}\n`);

            return 0;
        }

        let client: TrackerClient | undefined;
        const json = values.json === true;

        await command.run({
            values,
            positionals,
            client: () =>
                (client ??= new TrackerClient({
                    ...loadSettings(deps),
                    fetch: deps.fetch,
                })),
            print: (human, raw) =>
                deps.stdout(json ? `${JSON.stringify(raw, null, 2)}\n` : human),
            note: deps.stderr,
        });

        return 0;
    } catch (error) {
        if (error instanceof TrackerError) {
            deps.stderr(`${error.message}\n`);

            return error.exitCode;
        }

        throw error;
    }
}

function parse(
    command: Command,
    args: string[],
): { values: Values; positionals: string[] } {
    let parsed: { values: Values; positionals: string[] };

    try {
        parsed = parseArgs({
            args,
            options: {
                ...command.options,
                json: { type: 'boolean' },
                help: { type: 'boolean', short: 'h' },
            },
            allowPositionals: true,
            strict: true,
        });
    } catch (error) {
        throw new UsageError(
            `${(error as Error).message}\nUsage: ${command.usage}`,
        );
    }

    const [min, max] = command.positionals ?? [0, 0];
    const count = parsed.positionals.length;

    if (parsed.values.help !== true && (count < min || count > max)) {
        throw new UsageError(`Usage: ${command.usage}`);
    }

    return parsed;
}

function str(values: Values, name: string): string | undefined {
    const value = values[name];

    return typeof value === 'string' ? value : undefined;
}

function strings(values: Values, name: string): string[] {
    const value = values[name];

    return Array.isArray(value) ? value : [];
}

function issueFilters(values: Values) {
    const status = str(values, 'status');
    const type = str(values, 'type');
    const priority = str(values, 'priority');
    const archived = str(values, 'archived');
    const page = str(values, 'page');
    const perPage = str(values, 'per-page');

    return {
        project: str(values, 'project'),
        search: str(values, 'search'),
        status:
            status === undefined
                ? undefined
                : choice(status, STATUSES, 'status'),
        type: type === undefined ? undefined : choice(type, TYPES, 'type'),
        priority:
            priority === undefined
                ? undefined
                : choice(priority, PRIORITIES, 'priority'),
        label: str(values, 'label'),
        assignee: str(values, 'assignee'),
        parent: str(values, 'parent'),
        source: str(values, 'source'),
        archived:
            archived === undefined
                ? undefined
                : choice(archived, ARCHIVED_MODES, 'archived mode'),
        page: page === undefined ? undefined : positiveInteger(page, 'page'),
        perPage:
            perPage === undefined
                ? undefined
                : positiveInteger(perPage, 'per-page'),
    };
}

function issueChanges(values: Values): IssueChanges {
    const changes: IssueChanges = {};
    const type = str(values, 'type');
    const priority = str(values, 'priority');
    const labels = str(values, 'labels');

    if (str(values, 'title') !== undefined) {
        changes.title = str(values, 'title');
    }

    if (type !== undefined) {
        changes.type = choice(type, TYPES, 'type');
    }

    if (priority !== undefined) {
        changes.priority = choice(priority, PRIORITIES, 'priority');
    }

    if (labels !== undefined) {
        changes.labels = splitList(labels);
    }

    if (str(values, 'assignee') !== undefined) {
        changes.assignee = str(values, 'assignee');
    }

    if (str(values, 'parent') !== undefined) {
        changes.parent = str(values, 'parent');
    }

    if (str(values, 'description') !== undefined) {
        changes.description = str(values, 'description');
    }

    if (str(values, 'append-description') !== undefined) {
        changes.appendDescription = str(values, 'append-description');
    }

    return changes;
}
