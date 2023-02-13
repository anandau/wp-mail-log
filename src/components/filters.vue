<script setup>
import { Document,CloseBold } from "@element-plus/icons-vue"
import { ref } from "vue";
import { storeToRefs } from "pinia";
import conditions from "./conditions.vue";
import { useMailLogStore} from "../stores/maillog";

const store = useMailLogStore();
const filters = ref([]);

const filterRelation = [
    {
        value: 'and', label: 'AND', icon: ''
    },
    {
        value: 'or', label: 'OR', icon: ''
    },
];

const addFilter = (e) => {
    filters.value= [
        ...filters.value,
        {
            filter: '',
            key: '',
            operator: 'LIKE',
            value: '',
        }
    ];
    console.log('add filter ', filters.value);
}

const removeFilter = (e,id) => {
    filters.value = filters.value.filter((filter, i) => i !== id);
}

const applyFilter = (e) => {
    console.log('apply filter ', filters.value);
    store.setFilters(filters.value);
    store.fetchLogs();
}
</script>

<template>
    <div class="wml-filters-wrapper">
        <el-row class="wml-filter-row">
            <el-col :span="4">
                Filter Relation
            </el-col>
            <el-col :span="20">
                <el-select v-model="store.filterRelation" placeholder="OR">
                    <el-option
                        v-for="item in filterRelation"
                        :key="item.value"
                        :label="item.label"
                        :value="item.value"
                    />
                </el-select>
            </el-col>
        </el-row>
        <conditions v-for="(filter,index) in filters" :filterData="filter" :key="index" :removeFilter="removeFilter" :id="index" />

        <el-button @click="addFilter" >Add Filter</el-button>
        <el-button @click="applyFilter" >Apply Filter</el-button>
    </div>
</template>