<script setup>
import { ref } from 'vue';
import { storeToRefs } from "pinia";
import { useMailLogStore} from "../stores/maillog";
import { RefreshRight } from "@element-plus/icons-vue";

const store = useMailLogStore();
const { disableSingleSelectActions,singleMailSelectedData } = storeToRefs(store);
const showResendDialog = ref(false);
const attachedFiles = ref('');

const toEmail = ref([]);
const ccEmail = ref([]);
const bccEmail = ref([]);

const sendToEmail = ref([]);
const sendCcEmail = ref([]);
const sendBccEmail = ref([]);

const mailHeader = ref([]);

const onOpen = (e) => {
    showResendDialog.value = true;
    const data = singleMailSelectedData.value;
    attachedFiles.value = singleMailSelectedData.value?.dataFile;

    const header = data['headers'].split(/\r?\n/);
    var mailHeaderUpdate = [];
    header.forEach((h) => {
        if (h !== '') {
            var split = h.split(':');
            mailHeaderUpdate[split[0].trim()] = split[1].trim(); 
        }
    });
    mailHeader.value = mailHeaderUpdate;

    toEmail.value = data['to_email'].split(",").map(item => item.trim());
    ccEmail.value = mailHeaderUpdate['Cc']?.split(',').map(item => item.trim()) || [];
    bccEmail.value = mailHeaderUpdate['Bcc']?.split(',').map(item => item.trim()) || [];

    sendToEmail.value = data['to_email'].split(",").map(item => item.trim());
    sendCcEmail.value = mailHeaderUpdate['Cc']?.split(',').map(item => item.trim()) || [];
    sendBccEmail.value = mailHeaderUpdate['Bcc']?.split(',').map(item => item.trim()) || [];

    console.log('send to ... ', toEmail.value)
}
const onToEmailCheckChange = (checked,checkbox) => {
    var emails = sendToEmail.value;
    console.log('emails ', emails);
    console.log('email id ', checkbox.target.id);
    if (checked) {
        emails.push(checkbox.target.id.trim());
        // emails = emails.filter(e => e.trim() !== checkbox.target.id);
    } else {
        emails = emails.filter(e => e.trim() !== checkbox.target.id);
    }

    sendToEmail.value = emails;
    console.log('send to ', sendToEmail.value);
}
const ccEmailCheckChange = (checked,checkbox) => {
    var emails = sendCcEmail.value;
    if (checked) {
        emails.push(checkbox.target.id);
    } else {
        emails = emails.filter(e => e.trim() !== checkbox.target.id);
    }

    sendCcEmail.value = emails;
    console.log('send cc ', sendCcEmail.value);
}

const bccEmailCheckChange = (checked,checkbox) => {
    var emails = sendBccEmail.value;
    if (checked) {
        emails.push(checkbox.target.id);
    } else {
        emails = emails.filter(e => e.trim() !== checkbox.target.id);
    }

    sendBccEmail.value = emails;
    console.log('send bcc ', sendBccEmail.value);
}

const onConfirm = (e) => {
    console.log('on confirm');
    mailHeader.value['Cc'] = sendCcEmail.value;
    mailHeader.value['Bcc'] = sendBccEmail.value;

    var headerStr = '';
    Object.keys(mailHeader.value).forEach(k => {
        if (mailHeader.value[k] && mailHeader.value[k].length) {
            headerStr += `${k}: ${mailHeader.value[k]} \n`;
        }
    });

    const form_data = new FormData();
    form_data.append('id', singleMailSelectedData.value['id']);
    form_data.append('to_email', sendToEmail.value);
    form_data.append('type', 'resend');
    form_data.append('headers', headerStr);

    store.forwardEmail(form_data);
    // const response = await sendMail(sendData);
}
</script>

<template>
    <span>
        <el-button titie="Resend" :icon="RefreshRight" type="primary" @click="onOpen"  :disabled="disableSingleSelectActions" circle />
        <el-dialog
            v-model="showResendDialog"
            title="Notice"
            width="30%"
            destroy-on-close
            center
            >
        <el-row :gutter="20">
            Resend Content
        </el-row>
        <el-row v-if="toEmail.length">
            To 
            <el-checkbox v-for="(email,index) in toEmail" :key="index" checked
            :id="email" :label="email" :name="email" @change="(checked,event) => onToEmailCheckChange(checked,event)"/>
         </el-row>
         <el-row v-if="ccEmail.length">
            CC
            <el-checkbox v-for="(email,index) in ccEmail" :key="index" checked
            :id="email" :label="email" :name="email" @change="(checked,event) => ccEmailCheckChange(checked,event)"/>
         </el-row>
         <el-row v-if="bccEmail.length">
            BCC
            <el-checkbox v-for="(email,index) in bccEmail" :key="index" checked
            :id="email" :label="email" :name="email" @change="(checked,event) => bccEmailCheckChange(checked,event)"/>
         </el-row>
         <el-row v-if="attachedFiles">
            Attachments
            <div v-for="(file,index) in attachedFiles" :key="index">
                {{file.exist ? file.name : file.name + ' (not exist)'}}
            </div>
         </el-row>
         <template #footer>
            <span class="dialog-footer">
            <el-button @click="showResendDialog = false">Cancel</el-button>
            <el-button type="primary" @click="onConfirm">
                Confirm
            </el-button>
            </span>
        </template>
        </el-dialog>

    </span>
</template>
