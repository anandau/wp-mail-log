<script setup>
    const props = defineProps([ 'currentMail', 'rawHtml' ]);
    console.log(props.currentMail);
</script>

<template>
    
    <div class="wml-mail-preview">

        <el-input v-model="currentMail.sent_date" disabled>
            <template #prepend>Sent Date:</template>
        </el-input>

        <el-input v-model="currentMail.to_email" disabled>
            <template #prepend>To:</template>
        </el-input>

        <el-input v-model="currentMail.subject" disabled>
            <template #prepend>Subject:</template>
        </el-input>

        <div class="wml-body-wrapper" v-if="rawHtml">{{ currentMail.message }}</div>
        <div class="wml-body-wrapper" v-else v-html="currentMail.message"></div>
        
        
        <div class="info-item">
            <h4>Headers:</h4> 
            {{ currentMail.headers }}
        </div>
            
    </div>
</template>