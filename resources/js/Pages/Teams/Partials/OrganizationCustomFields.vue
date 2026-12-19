<script setup lang="ts">
import FormSection from '@/Components/FormSection.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Checkbox } from '@/packages/ui/src';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import { TrashIcon } from '@heroicons/vue/20/solid';
import { ref, watch } from 'vue';
import type { CustomField } from '@/packages/api/src';
import {
    customFieldKeyFromName,
    useCustomFieldsQuery,
    useCustomFieldsStore,
} from '@/utils/useCustomFields';

const { customFields } = useCustomFieldsQuery('client');
const { createCustomField, updateCustomField, deleteCustomField } = useCustomFieldsStore();

// Editable copies of the existing fields, keyed by id
const drafts = ref<Record<string, { name: string; is_unique: boolean; show_in_table: boolean }>>(
    {}
);
watch(
    customFields,
    (fields) => {
        drafts.value = Object.fromEntries(
            fields.map((field) => [
                field.id,
                {
                    name: field.name,
                    is_unique: field.is_unique,
                    show_in_table: field.show_in_table,
                },
            ])
        );
    },
    { immediate: true }
);

function isChanged(field: CustomField) {
    const draft = drafts.value[field.id];
    return (
        draft !== undefined &&
        (draft.name !== field.name ||
            draft.is_unique !== field.is_unique ||
            draft.show_in_table !== field.show_in_table)
    );
}

async function save(field: CustomField) {
    const draft = drafts.value[field.id];
    if (draft) {
        await updateCustomField({ id: field.id, body: { ...draft } });
    }
}

async function remove(field: CustomField) {
    if (
        window.confirm(`Delete the field "${field.name}"? Its values are removed from all clients.`)
    ) {
        await deleteCustomField(field.id);
    }
}

const newField = ref({ name: '', key: '', is_unique: false, show_in_table: false });
const keyEdited = ref(false);
watch(
    () => newField.value.name,
    (name) => {
        if (!keyEdited.value) {
            newField.value.key = customFieldKeyFromName(name);
        }
    }
);

async function add() {
    if (newField.value.name.trim() === '' || newField.value.key === '') {
        return;
    }
    const response = await createCustomField({
        entity_type: 'client',
        name: newField.value.name.trim(),
        key: newField.value.key,
        is_unique: newField.value.is_unique,
        show_in_table: newField.value.show_in_table,
    });
    if (response) {
        newField.value = { name: '', key: '', is_unique: false, show_in_table: false };
        keyEdited.value = false;
    }
}
</script>

<template>
    <FormSection @submitted="add">
        <template #title>Client Fields</template>
        <template #description>
            Add extra fields to clients, like a debtor number. The values can be edited per client
            and via the API, using the key of the field.
        </template>

        <template #form>
            <div class="col-span-6 space-y-3">
                <p v-if="customFields.length === 0" class="text-sm text-text-secondary">
                    No client fields yet.
                </p>
                <div
                    v-for="field in customFields"
                    :key="field.id"
                    class="flex flex-wrap items-center gap-3"
                    data-testid="custom_field_row">
                    <TextInput
                        v-if="drafts[field.id]"
                        v-model="drafts[field.id]!.name"
                        :aria-label="`Name of ${field.key}`"
                        class="flex-1 min-w-40"
                        type="text" />
                    <code class="text-xs text-text-secondary">{{ field.key }}</code>
                    <Field v-if="drafts[field.id]" orientation="horizontal" class="w-auto">
                        <Checkbox
                            :id="`custom_field_unique_${field.id}`"
                            v-model:checked="drafts[field.id]!.is_unique" />
                        <FieldLabel :for="`custom_field_unique_${field.id}`">Unique</FieldLabel>
                    </Field>
                    <Field v-if="drafts[field.id]" orientation="horizontal" class="w-auto">
                        <Checkbox
                            :id="`custom_field_column_${field.id}`"
                            v-model:checked="drafts[field.id]!.show_in_table" />
                        <FieldLabel :for="`custom_field_column_${field.id}`">Column</FieldLabel>
                    </Field>
                    <SecondaryButton
                        size="small"
                        :disabled="!isChanged(field)"
                        @click="save(field)">
                        Save
                    </SecondaryButton>
                    <button
                        type="button"
                        class="p-1 text-icon-default hover:text-destructive"
                        :aria-label="`Delete ${field.name}`"
                        @click="remove(field)">
                        <TrashIcon class="w-4 h-4" />
                    </button>
                </div>
            </div>

            <div class="col-span-6 border-t border-card-background-separator pt-5 space-y-3">
                <div class="grid sm:grid-cols-2 gap-3">
                    <Field>
                        <FieldLabel for="newCustomFieldName">Name</FieldLabel>
                        <TextInput
                            id="newCustomFieldName"
                            v-model="newField.name"
                            type="text"
                            placeholder="Debtor number" />
                    </Field>
                    <Field>
                        <FieldLabel for="newCustomFieldKey">Key</FieldLabel>
                        <TextInput
                            id="newCustomFieldKey"
                            v-model="newField.key"
                            type="text"
                            placeholder="debtor_number"
                            @input="keyEdited = true" />
                        <FieldDescription>
                            Used in the API. Lowercase letters, numbers and underscores. Can not be
                            changed later.
                        </FieldDescription>
                    </Field>
                </div>
                <Field orientation="horizontal">
                    <Checkbox id="newCustomFieldUnique" v-model:checked="newField.is_unique" />
                    <FieldLabel for="newCustomFieldUnique"
                        >Unique (a value can only be used by one client)</FieldLabel
                    >
                </Field>
                <Field orientation="horizontal">
                    <Checkbox
                        id="newCustomFieldShowInTable"
                        v-model:checked="newField.show_in_table" />
                    <FieldLabel for="newCustomFieldShowInTable"
                        >Show as a sortable column in the clients table</FieldLabel
                    >
                </Field>
            </div>
        </template>

        <template #actions>
            <PrimaryButton
                type="submit"
                :disabled="newField.name.trim() === '' || newField.key === ''">
                Add Field
            </PrimaryButton>
        </template>
    </FormSection>
</template>
