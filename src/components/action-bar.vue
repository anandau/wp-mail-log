<script setup>
    import { computed, ref } from "@vue/reactivity";
    import DatePicker from "./date-picker.vue";
    import { Delete, Right, RefreshRight, Refresh } from "@element-plus/icons-vue";
    import { storeToRefs } from "pinia";
    import { useMailLogStore} from "../stores/maillog";
    import mailForward from "./mail-forward.vue";
    import mailResend from "./mail-resend.vue";

    const store = useMailLogStore();
    const centerDialogVisible = ref(false)    
    const { selectedItems, disableDelete, disableSingleSelectActions, isLoading,singleMailSelectedData } = storeToRefs(store);
    console.log("disableDelete", disableDelete);

    function refresh(){
        store.fetchLogs();
    }

    function handleDelete(){
        store.deleteLog();
    }

</script>
<template>
    <div class="wml-control-wrapper">
        <div class="wml-left-actions">
            <DatePicker />
            <div class="wml-action-wrapper">

                <el-popconfirm
                    width="220"
                    confirm-button-text="OK"
                    cancel-button-text="No, Thanks"
                    icon=""
                    title="Are you sure to delete this?"
                    @confirm="handleDelete"
                >
                    <template #reference>
                        <el-button title="Delete" type="primary" :disabled="disableDelete" :icon="Delete" circle />
                    </template>
                </el-popconfirm> 
                
                <mailForward />
                <!-- <el-button title="Forward" :icon="Right" type="primary" :disabled="disableSingleSelectActions" circle /> -->
                <mailResend />
                <!-- <el-button titie="Resend" :icon="RefreshRight" type="primary" :disabled="disableSingleSelectActions" circle /> -->
            </div>
        </div>

        <div class="wml-right-actions">
            <el-button :loading="isLoading" type="primary" @click="refresh" :icon="Refresh" circle />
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