<script setup lang="ts">
import { BanknotesIcon } from '@heroicons/vue/20/solid';
import BillableRateInput from '@/packages/ui/src/Input/BillableRateInput.vue';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';

defineProps<{
    currency: string;
}>();

// Budget in cents
const model = defineModel<number | null | undefined>();
</script>

<template>
    <Field>
        <FieldLabel for="projectBudget" :icon="BanknotesIcon">Budget</FieldLabel>
        <BillableRateInput
            v-model="model"
            name="projectBudget"
            placeholder="Budget"
            :currency="currency" />
        <FieldDescription>
            The agreed budget. The dashboards compare it with the value of all hours.
        </FieldDescription>
    </Field>
</template>
