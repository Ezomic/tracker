const ATTACHMENT =
    /^https:\/\/dev\.azure\.com\/[^/?#]+\/(?:[^/?#]+\/)?_apis\/wit\/attachments\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:[?#]|$)/i;

/**
 * The attachment id of an Azure DevOps image address, or null for any other
 * address. The server decides whether this ticket may show it.
 */
export function azureAttachmentId(src: string): string | null {
    return ATTACHMENT.exec(src)?.[1]?.toLowerCase() ?? null;
}
