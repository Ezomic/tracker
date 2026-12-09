import { describe, expect, it } from 'vitest';
import { azureAttachmentId } from './azureImages';

const id = '7e8d904c-d2fd-41ef-9644-a75e1aaf8c3a';

describe('azureAttachmentId', () => {
    it('finds the id in an Azure attachment address', () => {
        expect(
            azureAttachmentId(
                `https://dev.azure.com/acme/d4565546-72ed-4a0c-a264-7096584ce648/_apis/wit/attachments/${id.toUpperCase()}?fileName=a.png`,
            ),
        ).toBe(id);
        expect(
            azureAttachmentId(
                `https://dev.azure.com/acme/_apis/wit/attachments/${id}`,
            ),
        ).toBe(id);
    });

    it('ignores every other address', () => {
        expect(azureAttachmentId('https://example.test/a.png')).toBeNull();
        expect(
            azureAttachmentId(
                `http://dev.azure.com/acme/_apis/wit/attachments/${id}`,
            ),
        ).toBeNull();
        expect(
            azureAttachmentId(
                `https://dev.azure.com.evil.test/acme/_apis/wit/attachments/${id}`,
            ),
        ).toBeNull();
        expect(
            azureAttachmentId(
                `https://dev.azure.com/acme/_apis/wit/attachments/${id}x`,
            ),
        ).toBeNull();
    });
});
