<script setup>
import { ref } from 'vue';
import { storeToRefs } from "pinia";
import { useMailLogStore} from "../stores/maillog";
import { Right } from "@element-plus/icons-vue";


const store = useMailLogStore();
const { disableSingleSelectActions,singleMailSelectedData } = storeToRefs(store);
const showForwardDialog = ref(false)
const sendToEmail = ref('')

const attachments = ref('');
const attachedFiles = ref('');
const selectedFiles = ref({});
const fileList = ref([]);

const onOpen = (e) => {
    showForwardDialog.value = true;
    attachments.value = singleMailSelectedData.value?.attachments == 'true';
    attachedFiles.value = singleMailSelectedData.value?.dataFile;


    console.log('files ', attachedFiles.value);
    
}
const onConfirm = (e) => {
    // showForwardDialog.value = false;
    console.log('data ', singleMailSelectedData);

    // const data = {};
    // data['id'] = singleMailSelectedData.value['id'];
    // data['to_email'] = sendToEmail.value;
    // data['type'] = 'forward';
    // data['includeAttachment'] = JSON.stringify(selectedFiles.value);
    // data['fileList'] = fileList.value;

    const form_data = new FormData();
    form_data.append('id', singleMailSelectedData.value['id']);
    form_data.append('to_email', sendToEmail.value);
    form_data.append('type', 'forward');
    form_data.append('includeAttachment', JSON.stringify(selectedFiles.value));

    Object.keys(fileList.value).forEach((key) => {
        form_data.append('file '+ key, fileList.value[key].raw);
    });

    store.forwardEmail(form_data);
    
    sendToEmail.value = '';
}

const onCheckChange = (checked,checkbox) => {
    const checkedFile = attachedFiles.value.filter((file) => file.path === checkbox.target.name )[0];
    
    // remove coment -> commentted to test
    // if(!checkedFile.exist){
    //     return;
    // }
    if(checked){
        selectedFiles.value[checkbox.target.name] = checkbox.target.value;
    }
    else{
        delete selectedFiles.value[checkbox.target.name];
    }
}

const handleRemove = (file, uploadFiles) => {
  fileList.value = uploadFiles;
}

const handleOnChange = (uploadFile, uploadFiles) => {
    fileList.value = uploadFiles;
}
</script>
<script>
</script>
<template>
    <span>
    <el-button title="Forward" :icon="Right" type="primary" :disabled="disableSingleSelectActions" 
    @click="onOpen" circle />
    
    <el-dialog
      v-model="showForwardDialog"
      title="Notice"
      width="30%"
      destroy-on-close
      center
    >
    <el-row :gutter="20">
      <span class="ml-3 w-35 text-gray-600 inline-flex items-center" style="width: 35%;"
        >To Email</span
      >
      <el-input
        v-model="sendToEmail"
        class="w-50 m-2"
        placeholder="Send To Email"
        style="width: 50%;"
      />
    </el-row>
    <el-row v-if="attachments">
        <el-checkbox v-for="(file,index) in attachedFiles" :key="index" :disabled="!file.exist"
         :label="file.exist ? file.name : file.name" :name="file.path" :value="file.path" :v-model="file.path"
         @change="(checked,event) => onCheckChange(checked,event)" validate-event="true" />
         <el-upload
            v-model="fileList"
            class="upload-demo"
            multiple
            :on-remove="handleRemove"
            :on-change="handleOnChange"
        >
            <el-button type="primary">Click to upload</el-button>
        </el-upload>
    </el-row>
      <template #footer>
        <span class="dialog-footer">
          <el-button @click="showForwardDialog = false">Cancel</el-button>
          <el-button type="primary" @click="onConfirm">
            Confirm
          </el-button>
        </span>
      </template>
    </el-dialog>
    </span>
  </template>
  
  
  <style scoped>
  .dialog-footer button:first-child {
    margin-right: 10px;
  }
  </style>