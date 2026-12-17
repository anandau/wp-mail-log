<script setup>
import { Document } from "@element-plus/icons-vue"
import { computed } from 'vue';

const props = defineProps([ 'currentMail', 'rawHtml' ]);
const baseUrl = WmlGlobalVar.upload_dir.replace(/\/$/, '');

const attachmentFiles = computed(() => {
    if (!props.currentMail.files) {
        return [];
    }
    return props.currentMail.files.split(',')
        .map(file => {
            const path = file.trim();
            if (!path) return null;
            const name = path.split('/').pop();
            const url  = baseUrl + '/' + path.replace(/^\//, '');
            return { name, url };
        })
        .filter(f => f !== null);
});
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

        <el-collapse model-value="content" >
            <el-collapse-item title="Mail Content" name="content">
                <div class="wml-body-wrapper" v-if="rawHtml">{{ currentMail.message }}</div>
                <div class="wml-body-wrapper" v-else v-html="currentMail.message"></div>
            </el-collapse-item>
            <el-collapse-item v-if="currentMail.attachments == 'true'" title="Attachments" name="attachments" class="wml-attach-files">
                <el-tooltip
                    class="box-item"
                    effect="dark"
                    :content="file.name"
                    placement="top"
                    v-for="(file, index) in attachmentFiles" :key="index"
                >
                    <a :href="file.url" target="_blank">
                        <el-icon><Document /></el-icon>
                    </a>
                </el-tooltip>
            </el-collapse-item>
            <el-collapse-item title="Headers" name="header">
                <div class="info-item">
                    {{ currentMail.headers }}
                </div>
            </el-collapse-item>
        </el-collapse>

    </div>
</template>
