<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useCreateRequest } from '@/composables/useCreateRequest';

// The choice of «Создать» laid out as cards, for a user with no drafts yet:
// what can be started is visible without opening a menu.
const { options, pending, error, create } = useCreateRequest();
</script>
<template>
    <div>
        <ul class="grid gap-3 sm:grid-cols-3" aria-label="Создать">
            <li v-for="option in options" :key="option.title">
                <component
                    :is="option.href ? Link : 'button'"
                    :href="option.href"
                    :type="option.href ? undefined : 'button'"
                    :disabled="option.href ? undefined : pending"
                    :aria-busy="(!option.href && pending) || undefined"
                    class="flex min-h-11 w-full items-start gap-3 rounded-xl border p-4 text-left transition-colors hover:bg-muted/50 focus-visible:outline-2 disabled:pointer-events-none disabled:opacity-60"
                    @click="option.draftType && create(option.draftType)"
                >
                    <component
                        :is="option.icon"
                        class="mt-0.5 size-5 shrink-0 text-muted-foreground"
                        aria-hidden="true"
                    /><span class="min-w-0"
                        ><span class="block font-medium">{{
                            option.title
                        }}</span
                        ><span
                            class="mt-1 block text-sm text-muted-foreground"
                            >{{ option.description }}</span
                        ></span
                    >
                </component>
            </li>
        </ul>
        <p v-if="error" class="mt-3 text-sm text-destructive" role="alert">
            {{ error }}
        </p>
    </div>
</template>
