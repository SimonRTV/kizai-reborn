<script setup lang="ts">
import { computed } from 'vue';
import { NativeSelect } from '@/components/ui/native-select';

const props = withDefaults(
    defineProps<{
        id: string;
        timezones: string[];
        defaultValue: string;
        name?: string;
        invalid?: boolean;
    }>(),
    { name: 'timezone', invalid: false },
);

const regionLabels: Record<string, string> = {
    Africa: 'Afrique',
    America: 'Amérique',
    Antarctica: 'Antarctique',
    Arctic: 'Arctique',
    Asia: 'Asie',
    Atlantic: 'Atlantique',
    Australia: 'Australie',
    Europe: 'Europe',
    Indian: 'Océan Indien',
    Pacific: 'Pacifique',
};

type TimezoneGroup = {
    label: string;
    options: { value: string; label: string }[];
};

/**
 * Identifiers grouped by region; the stored value is always offered, even when it left the server list.
 */
const groups = computed<TimezoneGroup[]>(() => {
    const identifiers = props.timezones.includes(props.defaultValue)
        ? props.timezones
        : [props.defaultValue, ...props.timezones].filter(Boolean);
    const byRegion = new Map<string, TimezoneGroup>();

    for (const identifier of identifiers) {
        const separator = identifier.indexOf('/');
        const region =
            separator === -1 ? 'Autres' : identifier.slice(0, separator);
        const label = regionLabels[region] ?? region;
        const group = byRegion.get(label) ?? { label, options: [] };

        group.options.push({
            value: identifier,
            label: identifier
                .slice(separator + 1)
                .replaceAll('_', ' ')
                .replaceAll('/', ' – '),
        });
        byRegion.set(label, group);
    }

    return [...byRegion.values()];
});
</script>

<template>
    <NativeSelect
        :id="id"
        :name="name"
        required
        class="h-10"
        :default-value="defaultValue"
        :aria-invalid="invalid"
    >
        <optgroup
            v-for="group in groups"
            :key="group.label"
            :label="group.label"
        >
            <option
                v-for="option in group.options"
                :key="option.value"
                :value="option.value"
            >
                {{ option.label }}
            </option>
        </optgroup>
    </NativeSelect>
</template>
