<template>
    <el-date-picker
        v-model="dates"
        type="daterange"
        unlink-panels
        range-separator="To"
        :start-placeholder="start_placeholder"
        end-placeholder="End date"
        popper-class="wml-date-picker-popup"
        :size="default"
        :shortcuts="shortcuts"
        value-format="YYYY-M-D"
        :default-value="default_dates"
        @change="updateResult"
      />
</template>

<script setup>
    import {ref} from "vue";
    import { useMailLogStore } from "../stores/maillog";
    import { storeToRefs } from "pinia";

    
    const store = useMailLogStore();

    const { dates } = storeToRefs(store);

    const shortcuts = [
  {
    text: 'Last week',
    value: () => {
      const end = new Date()
      const start = new Date()
      start.setTime(start.getTime() - 3600 * 1000 * 24 * 7)
      return [start, end]
    },
  },
  {
    text: 'Last month',
    value: () => {
      const end = new Date()
      const start = new Date()
      start.setTime(start.getTime() - 3600 * 1000 * 24 * 30)
      return [start, end]
    },
  },
  {
    text: 'Last 3 months',
    value: () => {
      const end = new Date()
      const start = new Date()
      start.setTime(start.getTime() - 3600 * 1000 * 24 * 90)
      return [start, end]
    },
  },
];

    const updateResult = () => { store.fetchLogs() }

</script>