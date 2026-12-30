import { router, usePage } from '@inertiajs/vue3';
import type { ComputedRef } from 'vue';
import { computed, ref } from 'vue';
import { trans } from 'laravel-vue-i18n';
import { toast } from '@/lib/toast';
import { update } from '@/routes/dashboard-design';

/**
 * The classic dashboard, the new one that matches the website, or next: flat, with cards and a
 * side column on Home.
 */
export type DashboardDesign = 'classic' | 'new' | 'next';

const pending = ref<DashboardDesign | null>(null);

function stored(value: unknown): DashboardDesign {
    return value === 'new' || value === 'next' ? value : 'classic';
}

export function useDashboardDesign(): {
    design: ComputedRef<DashboardDesign>;
    isNew: ComputedRef<boolean>;
    isNext: ComputedRef<boolean>;
    setDesign: (value: DashboardDesign) => void;
} {
    const page = usePage();

    const design = computed<DashboardDesign>(
        () => pending.value ?? stored(page.props.auth?.user?.dashboard_design),
    );
    const isNew = computed(() => design.value === 'new');
    const isNext = computed(() => design.value === 'next');

    function setDesign(value: DashboardDesign): void {
        if (value === design.value) {
            return;
        }

        const previous = design.value;

        pending.value = value;
        router.put(
            update.url(),
            { design: value },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () =>
                    toast.success(
                        value === 'new'
                            ? trans('You’re on the new dashboard')
                            : value === 'next'
                              ? trans('You’re on the next dashboard')
                              : trans('You’re back on the classic dashboard'),
                        {
                            action: {
                                label: trans('Undo'),
                                onClick: () => setDesign(previous),
                            },
                        },
                    ),
                onError: () =>
                    toast.error(trans('Couldn’t change the dashboard')),
                onFinish: () => (pending.value = null),
            },
        );
    }

    return { design, isNew, isNext, setDesign };
}
