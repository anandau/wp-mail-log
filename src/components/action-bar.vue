<script setup>
    import { computed } from "@vue/reactivity";
    import DatePicker from "./date-picker.vue";
    import { Delete, Right, RefreshRight, Refresh } from "@element-plus/icons-vue";
    import { storeToRefs } from "pinia";
    import { useMailLogStore} from "../stores/maillog";

    const store = useMailLogStore();
    
    const { selectedItems, disableDelete, disableSingleSelectActions } = storeToRefs(store);
    console.log("disableDelete", disableDelete);

    function refresh(){
        store.fetchLogs();
    }

    function handleDelete(){
        console.log(selectedItems.value);
        // Trigger Delete Action
    }

    

</script>
<template>
    <div class="wml-control-wrapper">
        <div class="wml-left-actions">
            <DatePicker />
            <div class="wml-action-wrapper">
                <el-button title="Delete" type="primary" @click="handleDelete" :disabled="disableDelete" :icon="Delete" circle />
                <el-button title="Forward" :icon="Right" type="primary" :disabled="disableSingleSelectActions" circle />
                <el-button titie="Resend" :icon="RefreshRight" type="primary" :disabled="disableSingleSelectActions" circle />
            </div>
        </div>

        <div class="wml-right-actions">
            Show Raw Html <el-switch />
            <el-button @click="refresh" :icon="Refresh" circle />
        </div>
       
    </div>
</template>
<style>
#wml-content .wml-control-wrapper {
    position: relative;
    display: flex;
    align-items: center;
    margin: 10px 0;
    padding: 10px;
    background-color: #fff;
    border: 1px solid #ccd0d4;
    border-radius: 3px;
    justify-content: space-between;
}
</style>