import React, { useState, useEffect } from "react";
import Modal from "../shared/Modal";
import { sendMail } from "./fetch";

function MailForward({ data, setOpen, showForwardPopup, onCancel, handleRefresh }) {
  
  const [sendToMail, setSendToMail] = useState('');
  const [includeAttachment, setIncludeAttachment] = useState(true);
  const [isLoading, setIsLoading] = useState(false);
  const [fileAttached, setFileAttached] = useState([]);
  const [attachFiles, setAttachFiles] = useState({});
  
  const [mailData, setMailData] = useState([]);
  
  useEffect(() => {
    setMailData(Object.entries(data).filter(([key, value]) =>
        key === 'to_email' || key === 'subject' || key === 'message')
        .map(([key, value]) => ({
            key,value
        })));
  }, [data]);

  useEffect(() => {
    data?.dataFile?.map((file)=> {
      file.exist && (
        attachFiles[file.name] = file.path
      )
    });
  }, [data.dataFile]);

  const handleSendMail = async () => {
    setIsLoading(true);
    data['to_email'] = sendToMail;
    
    const form_data = new FormData();
    form_data.append('id', data['id']);
    form_data.append('to_email', sendToMail);
    form_data.append('type', 'forward');
    form_data.append('includeAttachment', JSON.stringify(attachFiles));

    Object.keys(fileAttached).forEach((key) => {
      form_data.append('file '+ key, fileAttached[key]);
    });

    const response = await sendMail(form_data);
    setIsLoading(false);
    onCancel(false);
    handleRefresh();
  }

  const handleOnChangeFile = (event) => {
    if(event.target.checked){
      attachFiles[event.target.name] = event.target.value;
    }
    else{
      delete attachFiles[event.target.name];
    }

    setAttachFiles(attachFiles);
  }

  return (
      <>
      <div className="wml-forward-popup popup-overlay">
        <Modal
          disabledOkButton={sendToMail.trim() === ''}
          title="Mail Forward"
          description={""}
          open={showForwardPopup}
          setOpen={setOpen}
          onOkClick={handleSendMail}
          okBtnText="Forward"
          modalType="confirm"
          isLoading={false}
          isButtonLoading={isLoading}
          loadingDescription="Please wait, Mail sending..."
          onCancel={() => { onCancel(false) }}
          // isFooter={false}
        >
          <div className="wml-flex wml-justify-left wml-items-center wml-gap-4">
            <span className="wml-font-bold wml-w-4/12">To</span>
            <input type="text" className="text wml-w-8/12" onChange={(event) => setSendToMail(event.target.value)} />
          </div>
          {
            data?.attachments === 'true' && (
              <>
              <div className="wml-flex wml-justify-left wml-items-center wml-mt-4 wml-gap-4">
                <span className="wml-font-bold wml-w-4/12 wml-self-baseline">Original Attachments</span>
                <div className="wml-flex wml-flex-col wml-gap-2.5 wml-w-8/12">
                {
                  data?.dataFile.map((file) => 
                  <>
                    {
                      file.exist && (
                        <div className="wml-flex wml-items-center wml-gap-2.5">
                          <input type="checkbox" className="wml-checkbox" value={file.path} id={file.name} name={file.name} defaultChecked={true} onChange={(event) => handleOnChangeFile(event)} />
                          <label htmlFor={file.name}> {file.name}</label>
                          </div>
                      )
                    }
                    {
                      !file.exist && (
                        <div className="wml-flex wml-items-center wml-gap-2.5">
                          <div className="wml-text-red-600 wml-tooltip wml-self-baseline">X
                            <span className="wml-tooltiptext">Attachment not exist</span>
                          </div>
                          <label htmlFor={file.name}> {file.name}</label>
                        </div>
                      )
                    }
                    </>
                  )
              }
              </div>
              </div>
              
              <div className="wml-flex wml-justify-left wml-items-center wml-mt-4 wml-mb-4 wml-gap-4">
                <span className="wml-font-bold wml-w-4/12">Attach File</span>
                <input type="file" className="text wml-w-8/12" multiple onChange={(event) =>
                  setFileAttached(event.target.files)
                } />
              </div>
              </>
            )
          }
        </Modal>
      </div>
      </>
  )
}

export default MailForward;