export type QuestionKind = 'technical' | 'domain' | '';

export interface QuestionGroup {
    /** The repository the questions are about; '' for the ticket as a whole. */
    repository: string;
    /** Who answers them: the developer, the product owner, or '' when the check did not say. */
    kind: QuestionKind;
    /** Positions in the check's question list, so answers stay paired. */
    indices: number[];
}

const kindOrder: QuestionKind[] = ['technical', 'domain', ''];

/**
 * The check's questions grouped per repository (the ticket as a whole
 * first, then each repository in the order it first comes up), and within
 * that the technical choices before the questions for the product owner.
 */
export function groupQuestions(
    questions: string[],
    kinds: string[] = [],
    repositories: string[] = [],
): QuestionGroup[] {
    const repositoryOrder: string[] = [''];
    const groups = new Map<string, QuestionGroup>();

    questions.forEach((_, index) => {
        const repository = repositories[index] ?? '';
        const raw = kinds[index] ?? '';
        const kind: QuestionKind =
            raw === 'technical' || raw === 'domain' ? raw : '';
        const key = `${repository}\n${kind}`;

        if (!repositoryOrder.includes(repository)) {
            repositoryOrder.push(repository);
        }

        const group = groups.get(key) ?? { repository, kind, indices: [] };
        group.indices.push(index);
        groups.set(key, group);
    });

    return repositoryOrder.flatMap((repository) =>
        kindOrder
            .map((kind) => groups.get(`${repository}\n${kind}`))
            .filter((group): group is QuestionGroup => group !== undefined),
    );
}

/** "app" for "personabledevelopment/app": the repository without its owner. */
export function repositoryName(repository: string): string {
    return repository.slice(repository.lastIndexOf('/') + 1);
}
