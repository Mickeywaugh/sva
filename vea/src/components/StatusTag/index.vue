<template>
  <el-tag v-bind="statusTag">
    <bt-icon v-if="statusTag.icon" :icon-class="statusTag.icon" />
    {{ t(statusTag.label) }}{{ extraLabel }}
  </el-tag>
</template>

<script setup lang="ts">
  import { StatusMap, StatusTag } from "@/enums/app";
  const { t } = useI18n();

  defineOptions({
    name: "StatusTagCmp",
  });

  const UNKNOWN_TAG: StatusTag = { type: "info", effect: "light", label: "Unknown" };

  const props = defineProps<{
    modelValue?: number | null;
    map: StatusMap;
    extraLabel?: string | number;
  }>();

  const statusTag = computed<StatusTag>(() => {
    if (props.modelValue == null) return UNKNOWN_TAG;
    return props.map.get(props.modelValue) ?? UNKNOWN_TAG;
  });
</script>