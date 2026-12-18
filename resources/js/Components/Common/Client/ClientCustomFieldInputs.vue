<script setup lang="ts">
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import { useCustomFieldsQuery } from '@/utils/useCustomFields';

const values = defineModel<Record<string, string | null>>({ required: true });

const { customFields } = useCustomFieldsQuery('client');
</script>

<template>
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
</template>
