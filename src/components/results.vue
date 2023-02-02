<script setup>
    import { computed } from "vue";
    import { useMailLogStore } from "../stores/maillog";
    import { storeToRefs } from "pinia";

    const store = useMailLogStore();
    const { mails, selectedItems, totalRows, currentPage, pageSize } = storeToRefs(store);
    
    const handleSelectionChange = (selected) => { 
        selectedItems.value = selected.map( (item) =>  item.id);     
    }

    const handleSizeChange = (val) => {
        pageSize.value = val;
    }

    const cellClassName = ({ row, column, rowIndex, columnIndex }) => {
        return `wml-cell wml-${column.property}`;
    }

    const headerRowClassName = () => {
        return 'wml-header-row';
    }

    const total = computed(() => {
        return totalRows.value;
    }); 
</script>

<template>
    
    <el-table 
        :data="mails" 
        style="width: 100%"
        :cell-class-name="cellClassName"
        :header-row-class-name="headerRowClassName"
        @selection-change="handleSelectionChange">
        <!-- <el-table-column type="expand">
            <template #default="props">Hello</template>
        </el-table-column>     -->
        <el-table-column type="selection" width="55" />
        <el-table-column prop="id" label="Id" width="100" />
        <el-table-column prop="to_email" label="To Email"/>
        <el-table-column prop="subject" label="Subject" />
        <el-table-column prop="message" label="Message" />
        <el-table-column prop="headers" label="Headers" />
        <el-table-column prop="sent_date" label="Sent Date" />
    </el-table>
    Page size{{ pageSize }}
    <hr/>
    
    {{  total }}
     <el-pagination
        layout="total, sizes, prev, pager, next" 
        :total="16"
        :page-sizes="[1, 5, 10, 20, 30, 40]" 
        :page-size="pageSize"
        @size-change="handleSizeChange"
        

    />

    
</template>