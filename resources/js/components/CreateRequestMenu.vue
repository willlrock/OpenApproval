<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Plus, ChevronDown } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuItem,
} from '@/components/ui/dropdown-menu';
import { useCreateRequest } from '@/composables/useCreateRequest';

const { options, pending, error, create } = useCreateRequest();
</script>
<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child
            ><Button :disabled="pending"
                ><Plus class="size-4" />{{ pending ? 'Создаём…' : 'Создать'
                }}<ChevronDown class="size-4" /></Button
        ></DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-72">
            <template v-for="option in options" :key="option.title">
                <DropdownMenuItem v-if="option.href" as-child
                    ><Link :href="option.href"
                        ><component :is="option.icon" class="size-4" />
                        <div>
                            <div>{{ option.title }}</div>
                            <div class="text-xs text-muted-foreground">
                                {{ option.description }}
                            </div>
                        </div></Link
                    ></DropdownMenuItem
                >
                <DropdownMenuItem v-else @select="create(option.draftType!)"
                    ><component :is="option.icon" class="size-4" />
                    <div>
                        <div>{{ option.title }}</div>
                        <div class="text-xs text-muted-foreground">
                            {{ option.description }}
                        </div>
                    </div></DropdownMenuItem
                >
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
    <p v-if="error" class="max-w-sm text-sm text-destructive" role="alert">
        {{ error }}
    </p>
</template>
