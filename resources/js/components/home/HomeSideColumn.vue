<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { CircleAlert, Info, TriangleAlert } from '@lucide/vue';
import { computed } from 'vue';
import type { Component } from 'vue';
import { issueHref } from '@/components/home/home';
import type { HomeIssue } from '@/components/home/home';
import type { HomeDeploy } from '@/components/home/HomeRecentDeploys.vue';
import { triggerLabel } from '@/components/apps/appTypes';
import { deployUrl } from '@/lib/deployment';
import { timeAgo } from '@/lib/timeAgo';
import { onWorkspace } from '@/lib/workspaceRoute';
import memberRoutes from '@/routes/workspace/members';

export type HomeMember = {
    id: number;
    name: string;
    avatar: string | null;
};

/**
 * Home's side column on the next dashboard: what needs a look, the latest deploys, and the
 * workspace's people. Each list is short; the full one is a link away.
 */
const { issues, deploys, members, slug } = defineProps<{
    issues: HomeIssue[];
    deploys: HomeDeploy[];
    members: { people: HomeMember[]; total: number } | null;
    slug: string;
}>();

const page = usePage<{ workspace: { url: string } }>();

const ISSUES = 4;
const DEPLOYS = 5;

const shownIssues = computed(() => issues.slice(0, ISSUES));
const shownDeploys = computed(() => deploys.slice(0, DEPLOYS));
const membersHref = computed(() => onWorkspace(memberRoutes.index(slug)).url);

const severityIcon: Record<HomeIssue['severity'], Component> = {
    critical: CircleAlert,
    warning: TriangleAlert,
    notice: Info,
};

const severityTile: Record<HomeIssue['severity'], string> = {
    critical: 'bg-(--dash-next-card-a) text-(--dash-next-card-red)',
    warning: 'bg-(--dash-next-card-a) text-(--dash-next-card-ink)',
    notice: 'bg-(--dash-next-card-b) text-(--dash-next-card-ink)',
};

function deployDot(state: HomeDeploy['state']): string {
    if (state === 'failed') return 'bg-status-down';
    if (state === 'queued' || state === 'running') return 'bg-status-deploying';
    if (state === 'succeeded') return 'bg-status-live';

    return 'bg-status-stopped';
}

function initials(name: string): string {
    const parts = name.trim().split(/\s+/);

    return ((parts[0]?.[0] ?? '') + (parts[1]?.[0] ?? '')).toUpperCase();
}

const row =
    'flex w-full min-w-0 items-start gap-2 rounded-[8px] p-1 transition-colors hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <div class="flex flex-col gap-6 px-5 py-[22px] font-ui">
        <section class="flex flex-col gap-3" aria-labelledby="side-issues">
            <h2
                id="side-issues"
                class="flex h-7 items-center pl-1 text-[14px]/5 font-semibold text-fg-primary"
            >
                {{ $t('Needs a look') }}
            </h2>
            <ul v-if="shownIssues.length" class="flex flex-col gap-2">
                <li v-for="issue in shownIssues" :key="issue.id">
                    <Link
                        :href="issueHref(issue.href, page.props.workspace.url)"
                        :class="row"
                    >
                        <span
                            class="flex size-6 shrink-0 items-center justify-center rounded-[8px]"
                            :class="severityTile[issue.severity]"
                            aria-hidden="true"
                        >
                            <component
                                :is="severityIcon[issue.severity]"
                                class="size-4"
                                :stroke-width="1.8"
                            />
                        </span>
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span
                                class="truncate text-[14px]/5 text-fg-primary"
                                >{{ issue.title }}</span
                            >
                            <span
                                class="truncate text-[12px]/[18px] text-fg-muted"
                                >{{
                                    issue.since
                                        ? timeAgo(issue.since)
                                        : issue.brief
                                }}</span
                            >
                        </span>
                    </Link>
                </li>
            </ul>
            <p v-else class="pl-1 text-[12px]/[18px] text-fg-muted">
                {{ $t('Nothing needs a look.') }}
            </p>
        </section>

        <section class="flex flex-col gap-3" aria-labelledby="side-deploys">
            <h2
                id="side-deploys"
                class="flex h-7 items-center pl-1 text-[14px]/5 font-semibold text-fg-primary"
            >
                {{ $t('Recent deploys') }}
            </h2>
            <ol v-if="shownDeploys.length" class="relative flex flex-col gap-2">
                <li
                    v-for="(deploy, index) in shownDeploys"
                    :key="deploy.id"
                    class="relative"
                >
                    <!-- The line that joins one deploy to the next, as on a timeline. -->
                    <span
                        v-if="index < shownDeploys.length - 1"
                        class="absolute top-8 bottom-[-6px] left-4 w-px bg-edge"
                        aria-hidden="true"
                    />
                    <component
                        :is="deploy.serviceKey ? Link : 'div'"
                        :href="
                            deploy.serviceKey
                                ? deployUrl(
                                      slug,
                                      deploy.machineId,
                                      deploy.serviceKey,
                                  )
                                : undefined
                        "
                        :class="
                            deploy.serviceKey
                                ? row
                                : 'flex w-full min-w-0 items-start gap-2 p-1'
                        "
                    >
                        <span
                            class="flex size-6 shrink-0 items-center justify-center rounded-full bg-surface-avatar"
                            aria-hidden="true"
                        >
                            <span
                                class="size-2 rounded-full"
                                :class="deployDot(deploy.state)"
                            />
                        </span>
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span
                                class="truncate text-[14px]/5 text-fg-primary"
                                >{{ deploy.name }}</span
                            >
                            <span
                                class="truncate text-[12px]/[18px] text-fg-muted"
                                >{{ deploy.machine }} ·
                                {{ triggerLabel(deploy.trigger, deploy.kind) }}
                                · {{ timeAgo(deploy.createdAt) }}</span
                            >
                        </span>
                    </component>
                </li>
            </ol>
            <p v-else class="pl-1 text-[12px]/[18px] text-fg-muted">
                {{ $t('No deploys yet.') }}
            </p>
        </section>

        <section
            v-if="members && members.people.length"
            class="flex flex-col gap-3"
            aria-labelledby="side-members"
        >
            <h2
                id="side-members"
                class="flex h-7 items-center justify-between pl-1 text-[14px]/5 font-semibold text-fg-primary"
            >
                {{ $t('Members') }}
                <Link
                    v-if="members.total > members.people.length"
                    :href="membersHref"
                    class="rounded-[6px] px-1 text-[12px]/[18px] font-normal text-fg-muted transition-colors hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                    >{{
                        $t('All :count', { count: String(members.total) })
                    }}</Link
                >
            </h2>
            <ul class="flex flex-col gap-2">
                <li
                    v-for="member in members.people"
                    :key="member.id"
                    class="flex h-8 min-w-0 items-center gap-2 py-1 pr-2 pl-1"
                >
                    <img
                        v-if="member.avatar"
                        :src="member.avatar"
                        alt=""
                        class="size-6 shrink-0 rounded-full object-cover"
                    />
                    <span
                        v-else
                        class="flex size-6 shrink-0 items-center justify-center rounded-full bg-surface-avatar text-[10px]/3 font-semibold text-fg-secondary"
                        aria-hidden="true"
                        >{{ initials(member.name) }}</span
                    >
                    <span class="truncate text-[14px]/5 text-fg-primary">{{
                        member.name
                    }}</span>
                </li>
            </ul>
        </section>
    </div>
</template>
