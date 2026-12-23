<script setup lang="ts">
import type { PropType } from 'vue';
import { index } from '@/routes/properties';
import type { Paginator } from '@/types';
import IxMapAlt1 from '~icons/ix/map-alt-1';
import PhListBold from '~icons/ph/list-bold';
import UilFilter from '~icons/uil/filter';
type Option = {
    value: string;
    label: string;
};

type PropertyFilterState = {
    neighbourhoods: string[];
    hide_taken_properties: boolean;
    bedrooms_range: [number, number];
    furnished: string;
    type: string;
    available_from: string;
    available_to: string;
    sort: 'price_asc' | 'price_desc' | 'newest' | 'oldest';
};

const ViewMode = {
    List: 'list',
    Map: 'map',
} as const;

type ViewModeValue = (typeof ViewMode)[keyof typeof ViewMode];

const SortValue = {
    Newest: 'newest',
} as const;

type Ad = {
    id: number;
    url: string;
    image_url: string;
    position: number;
};

type ListItem =
    | { type: 'property'; property: App.Data.PropertyData }
    | { type: 'ad'; ad: Ad; key: string };

const props = defineProps({
    properties: {
        type: Object as PropType<Paginator<App.Data.PropertyData>>,
        required: true,
    },
    ads: {
        type: Array as PropType<Ad[]>,
        default: () => [],
    },
    ad_offset: {
        type: Number,
        default: 0,
    },
    ad_insert_after: {
        type: Array as PropType<number[]>,
        default: () => [],
    },
    can_create: {
        type: Boolean,
        required: true,
    },
    filters: {
        type: Object as PropType<{
            neighbourhoods: string[];
            availability: 'all' | 'available' | null;
            bedrooms_min: number | null;
            bedrooms_max: number | null;
            furnished: App.Enums.PropertyFurnished | null;
            type: App.Enums.PropertyLeaseType | null;
            available_from: string | null;
            available_to: string | null;
            sort: 'price_asc' | 'price_desc' | 'newest' | 'oldest';
            view: ViewModeValue;
        }>,
        required: true,
    },
    neighbourhood_options: {
        type: Array as PropType<Option[]>,
        required: true,
    },
    furnished_options: {
        type: Array as PropType<Option[]>,
        required: true,
    },
    type_options: {
        type: Array as PropType<Option[]>,
        required: true,
    },
});
const { t } = useI18n();

const listItems = computed((): ListItem[] => {
    const properties = props.properties.data;
    const ads = props.ads;

    if (ads.length === 0 || properties.length === 0) {
        return properties.map((property) => ({
            type: 'property' as const,
            property,
        }));
    }

    const insertAfter = new Set(props.ad_insert_after);
    const from = props.properties.from ?? 1;
    const items: ListItem[] = [];
    let adCursor = props.ad_offset;

    properties.forEach((property, index) => {
        items.push({ type: 'property', property });

        if (!insertAfter.has(index)) {
            return;
        }

        const ad = ads[adCursor % ads.length];
        items.push({
            type: 'ad',
            ad,
            key: `ad-${ad.id}-${from + index}`,
        });
        adCursor += 1;
    });

    return items;
});

const activeView = ref<ViewModeValue>(props.filters.view ?? ViewMode.List);
const showFilters = ref(true);
function initialBedroomsRange(): [number, number] {
    const min = props.filters.bedrooms_min;
    const max = props.filters.bedrooms_max;

    if (min !== null && max !== null) {
        return [Math.min(min, max), Math.max(min, max)];
    }

    if (min !== null) {
        return [min, min];
    }

    return [1, 10];
}

const filters = ref<PropertyFilterState>({
    neighbourhoods: Array.isArray(props.filters.neighbourhoods)
        ? [...props.filters.neighbourhoods]
        : [],
    hide_taken_properties: props.filters.availability === 'available',
    bedrooms_range: initialBedroomsRange(),
    furnished: props.filters.furnished ?? '',
    type: props.filters.type ?? '',
    available_from: props.filters.available_from?.slice(0, 10) ?? '',
    available_to: props.filters.available_to?.slice(0, 10) ?? '',
    sort: props.filters.sort ?? SortValue.Newest,
});

function updateFilters(value: PropertyFilterState): void {
    filters.value = value;
}

function roundBedrooms(value: number): number {
    return Math.round((value + Number.EPSILON) * 2) / 2;
}

function buildQuery(
    value: PropertyFilterState,
): Record<string, string | string[]> {
    const query: Record<string, string | string[]> = {};
    const bedroomsMin = roundBedrooms(value.bedrooms_range[0]);
    const bedroomsMax = roundBedrooms(value.bedrooms_range[1]);

    if (activeView.value === ViewMode.Map) {
        query.view = ViewMode.Map;
    }

    if ((value.neighbourhoods ?? []).length > 0) {
        query.neighbourhoods = value.neighbourhoods;
    }

    if (value.hide_taken_properties) {
        query.availability = 'available';
    }

    if (!(bedroomsMin === 1 && bedroomsMax === 10)) {
        query.bedrooms_min = bedroomsMin.toString();
        query.bedrooms_max = bedroomsMax.toString();
    }

    if (value.furnished !== '') {
        query.furnished = value.furnished;
    }

    if (value.type !== '') {
        query.type = value.type;
    }

    if (value.type === 'medium_term' && value.available_from !== '') {
        query.available_from = value.available_from;
    }

    if (value.type === 'medium_term' && value.available_to !== '') {
        query.available_to = value.available_to;
    }

    if (value.sort !== SortValue.Newest) {
        query.sort = value.sort;
    }

    return query;
}

function syncFiltersToUrl(): void {
    router.get(index(), buildQuery(filters.value), {
        preserveScroll: true,
        preserveState: true,
    });
}

watch(
    () => ({ ...filters.value }),
    () => {
        syncFiltersToUrl();
    },
    { deep: true },
);

watch(
    () => filters.value.type,
    (type) => {
        if (type !== 'medium_term') {
            filters.value.available_from = '';
            filters.value.available_to = '';
        }
    },
);

watch(activeView, () => {
    syncFiltersToUrl();
});
</script>

<template>
    <Head :title="t('common.properties', 2)" />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-lg font-semibold">{{ t('common.properties', 2) }}</h1>
        <div class="flex items-center gap-2">
            <Button variant="outline" @click="showFilters = !showFilters">
                <UilFilter />
            </Button>
            <div
                class="inline-flex items-center rounded-md border border-input p-0.5"
            >
                <Button
                    type="button"
                    size="sm"
                    :variant="
                        activeView === ViewMode.List ? 'secondary' : 'ghost'
                    "
                    @click="activeView = ViewMode.List"
                >
                    <PhListBold class="size-6 text-primary" />
                    {{ t('common.listView') }}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    :variant="
                        activeView === ViewMode.Map ? 'secondary' : 'ghost'
                    "
                    @click="activeView = ViewMode.Map"
                    ><IxMapAlt1 class="size-6 text-primary" />
                    {{ t('common.mapView') }}
                </Button>
            </div>
        </div>
    </div>

    <SubscriptionSubscribeButton />

    <SubscriptionPromptBanner />

    <PropertyFilters
        :filters="filters"
        :neighbourhood_options="neighbourhood_options"
        :furnished_options="furnished_options"
        :type_options="type_options"
        @update:filters="updateFilters"
        v-if="showFilters"
    />

    <div
        v-if="properties.data.length === 0"
        class="text-sm text-muted-foreground"
    >
        {{ t('common.noPropertiesAddedYet') }}
    </div>

    <div
        class="grid grid-cols-1 gap-6 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4"
    >
        <template v-for="item in listItems" :key="item.type === 'property' ? item.property.id : item.key">
            <PropertyCard
                v-if="item.type === 'property'"
                :property="item.property"
            />
            <AdCard v-else :ad="item.ad" />
        </template>
    </div>

    <PaginationNav
        :links="properties.links"
        :from="properties.from"
        :to="properties.to"
        :total="properties.total"
    />
</template>
