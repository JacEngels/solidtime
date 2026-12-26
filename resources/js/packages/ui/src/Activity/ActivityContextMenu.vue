<script setup lang="ts">
import { ref } from 'vue';
import { ArrowUturnLeftIcon, EyeSlashIcon, FolderIcon, PlusIcon } from '@heroicons/vue/20/solid';
import {
    ContextMenu,
    ContextMenuContent,
    ContextMenuItem,
    ContextMenuSeparator,
    ContextMenuSub,
    ContextMenuSubContent,
    ContextMenuSubTrigger,
    ContextMenuTrigger,
} from '../context-menu';

defineProps<{
    /** What is selected, e.g. "2 items" */
    label: string;
    /** Whether the selection has activity that isn't in a time entry yet */
    canAssign: boolean;
    /** Whether some of the selection is assigned */
    canUnassign: boolean;
}>();

const emit = defineEmits<{
    'create-entry': [];
    'not-work': [];
    unassign: [];
}>();

// The picker isn't made of menu items; selecting this hidden one closes the whole menu
const closer = ref<InstanceType<typeof ContextMenuItem> | null>(null);
function close() {
    (closer.value?.$el as HTMLElement | undefined)?.click();
}
</script>

<template>
    <ContextMenu>
        <ContextMenuTrigger as-child>
            <slot />
        </ContextMenuTrigger>
        <ContextMenuContent class="w-56"
            ><div data-testid="activity_menu">
                <ContextMenuSub>
                    <ContextMenuSubTrigger :disabled="!canAssign" class="gap-2">
                        <FolderIcon class="h-4 w-4 text-text-tertiary" />
                        {{ label ? `Assign ${label} to` : 'Assign to' }}
                    </ContextMenuSubTrigger>
                    <ContextMenuSubContent class="p-0" :side-offset="4">
                        <slot name="picker" :close="close" />
                        <ContextMenuItem ref="closer" class="hidden" />
                    </ContextMenuSubContent>
                </ContextMenuSub>
                <ContextMenuItem class="gap-2" @select="emit('create-entry')">
                    <PlusIcon class="h-4 w-4 text-text-tertiary" />
                    Create time entry
                </ContextMenuItem>
                <ContextMenuSeparator />
                <ContextMenuItem class="gap-2" :disabled="!canAssign" @select="emit('not-work')">
                    <EyeSlashIcon class="h-4 w-4 text-text-tertiary" />
                    Mark as not work
                </ContextMenuItem>
                <ContextMenuItem v-if="canUnassign" class="gap-2" @select="emit('unassign')">
                    <ArrowUturnLeftIcon class="h-4 w-4 text-text-tertiary" />
                    Remove assignment
                </ContextMenuItem>
            </div></ContextMenuContent
        >
    </ContextMenu>
</template>
