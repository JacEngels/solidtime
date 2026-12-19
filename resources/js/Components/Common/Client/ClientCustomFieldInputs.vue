<script setup lang="ts">
import { nextTick, ref } from 'vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import { Checkbox } from '@/packages/ui/src';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import { PlusIcon } from '@heroicons/vue/20/solid';
import {
    customFieldKeyFromName,
    useCustomFieldsQuery,
    useCustomFieldsStore,
} from '@/utils/useCustomFields';
import { canManageCustomFields } from '@/utils/permissions';

const values = defineModel<Record<string, string | null>>({ required: true });

const { customFields } = useCustomFieldsQuery('client');
const { createCustomField } = useCustomFieldsStore();

// Owners and admins can add a new field definition right here, without going to the organization settings
const canManage = canManageCustomFields();
const adding = ref(false);
const newFieldName = ref('');
const newFieldUnique = ref(false);
const newFieldShowInTable = ref(false);
const newFieldInput = ref<InstanceType<typeof TextInput> | null>(null);
const savingField = ref(false);

async function startAdding() {
    adding.value = true;
    await nextTick();
    newFieldInput.value?.focus();
}

function cancelAdding() {
    adding.value = false;
    newFieldName.value = '';
    newFieldUnique.value = false;
    newFieldShowInTable.value = false;
}

async function addField() {
    const name = newFieldName.value.trim();
    const key = customFieldKeyFromName(name);
    if (name === '' || key === '' || savingField.value) {
        return;
    }
    savingField.value = true;
    try {
        const response = await createCustomField({
            entity_type: 'client',
            name,
            key,
            is_unique: newFieldUnique.value,
            show_in_table: newFieldShowInTable.value,
        });
        if (response) {
            cancelAdding();
            await nextTick();
            document.getElementById(`clientCustomField_${key}`)?.focus();
        }
    } finally {
        savingField.value = false;
    }
}
</script>

<template>
    <div v-if="customFields.length > 0 || canManage" class="space-y-3">
        <div v-if="customFields.length > 0" class="grid sm:grid-cols-2 gap-4">
            <Field v-for="field in customFields" :key="field.id">
                <FieldLabel :for="`clientCustomField_${field.key}`">{{ field.name }}</FieldLabel>
                <TextInput
                    :id="`clientCustomField_${field.key}`"
                    v-model="values[field.key]"
                    type="text"
                    :name="field.key"
                    :placeholder="field.name"
                    class="block w-full" />
            </Field>
        </div>

        <template v-if="canManage">
            <div
                v-if="adding"
                class="flex flex-wrap items-center gap-3"
                data-testid="client_custom_field_add_form">
                <TextInput
                    ref="newFieldInput"
                    v-model="newFieldName"
                    aria-label="New field name"
                    type="text"
                    placeholder="Field name, e.g. Debtor number"
                    class="flex-1 min-w-40"
                    @keydown.enter.prevent="addField"
                    @keydown.esc.stop.prevent="cancelAdding" />
                <Field orientation="horizontal" class="w-auto">
                    <Checkbox id="clientCustomFieldNewUnique" v-model:checked="newFieldUnique" />
                    <FieldLabel for="clientCustomFieldNewUnique">Unique</FieldLabel>
                </Field>
                <Field orientation="horizontal" class="w-auto">
                    <Checkbox
                        id="clientCustomFieldNewShowInTable"
                        v-model:checked="newFieldShowInTable" />
                    <FieldLabel for="clientCustomFieldNewShowInTable">Column</FieldLabel>
                </Field>
                <PrimaryButton
                    type="button"
                    :loading="savingField"
                    :disabled="newFieldName.trim() === '' || savingField"
                    @click="addField">
                    Add
                </PrimaryButton>
                <SecondaryButton type="button" @click="cancelAdding">Cancel</SecondaryButton>
            </div>
            <button
                v-else
                type="button"
                class="inline-flex items-center gap-1 text-sm text-text-secondary hover:text-text-primary"
                @click="startAdding">
                <PlusIcon class="w-4 h-4" />
                Add field
            </button>
        </template>
    </div>
</template>
