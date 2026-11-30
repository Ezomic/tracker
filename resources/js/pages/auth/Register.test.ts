import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n, setLocale } from '@/i18n';
import Register from './Register.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Form: { render: () => null },
    Link: { template: '<a><slot /></a>' },
}));

describe('Register', () => {
    it.each([
        ['en', 'You need an invitation to create an account.'],
        ['nl', 'Je hebt een uitnodiging nodig om een account aan te maken.'],
    ] as const)('says an invitation is needed (%s)', (locale, line) => {
        setLocale(locale);

        const wrapper = mount(Register, {
            global: { plugins: [i18n], stubs: { TextLink: true } },
        });

        expect(wrapper.text()).toContain(line);
    });
});
