import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import AdvisoriesSection from '@/components/app/AdvisoriesSection.vue';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', async (original) => ({
    ...(await original<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { can: { manage: true } } }),
    useHttp: (data: object) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            post,
            reset: vi.fn(),
            clearErrors: vi.fn(),
        }),
}));

const field = (id: string) =>
    document.getElementById(id) as HTMLInputElement | HTMLSelectElement;

const draft: App.Data.Advisories.AdvisoryDraftData = {
    identifier: 'CVE-2026-1',
    title: 'Remote code execution',
    url: 'https://github.com/advisories/GHSA-1',
    severity: 'critical',
    packages: [
        {
            ecosystem: 'composer',
            name: 'livewire/livewire',
            used: true,
            affected: [{ range: '>= 4.3.2, < 4.4.14', fixed: '4.4.14' }],
        },
        {
            ecosystem: 'npm',
            name: 'livewire',
            used: false,
            affected: [{ range: '< 2.0.0', fixed: null }],
        },
    ],
};

let wrapper: ReturnType<typeof mount>;

beforeEach(async () => {
    wrapper = mount(AdvisoriesSection, {
        attachTo: document.body,
        props: {
            advisories: [],
            targets: [
                { value: 'composer', label: 'Composer', package: true },
                { value: 'npm', label: 'npm', package: true },
            ],
            severities: [{ value: 'critical', label: 'Critical' }],
            packageNames: [],
        },
    });
    await wrapper.get('button').trigger('click');
    await flushPromises();
});

afterEach(() => {
    wrapper.unmount();
    post.mockReset();
});

async function fillIn(): Promise<void> {
    field('advisory-link')
        .closest('form')!
        .dispatchEvent(new Event('submit', { cancelable: true }));
    await flushPromises();
}

it('fills in the form from the advisory, one package at a time', async () => {
    post.mockResolvedValue(draft);
    await fillIn();

    expect(field('advisory-title').value).toBe('Remote code execution');
    expect(field('advisory-identifier').value).toBe('CVE-2026-1');
    expect(field('advisory-severity').value).toBe('critical');
    expect(field('advisory-target').value).toBe('composer');
    expect(field('advisory-name').value).toBe('livewire/livewire');

    const chooser = field('advisory-package');
    chooser.value = '1';
    chooser.dispatchEvent(new Event('change'));
    await flushPromises();

    expect(field('advisory-target').value).toBe('npm');
    expect(field('advisory-name').value).toBe('livewire');
    expect(field('advisory-title').value).toBe('Remote code execution');
});

it('leaves the form alone when the advisory cannot be read', async () => {
    post.mockRejectedValue(new Error('422'));
    await fillIn();

    expect(field('advisory-title').value).toBe('');
    expect(document.getElementById('advisory-package')).toBeNull();
});
