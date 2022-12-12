import React, { useState, useEffect } from "react";
import Modal from "../shared/Modal";
import { sendMail } from "./fetch";

function MailForward({ data, setOpen, showForwardPopup, onCancel, handleRefresh }) {
  
  const [sendToMail, setSendToMail] = useState('');
  const [includeAttachment, setIncludeAttachment] = useState(true);
  const [isLoading, setIsLoading] = useState(false);
  const [fileAttached, setFileAttached] = useState([]);
  const [attachFiles, setAttachFiles] = useState({});
  const [error, setError] = useState('');
  
  const [mailData, setMailData] = useState([]);
  
  useEffect(() => {
    setMailData(Object.entries(data).filter(([key, value]) =>
        key === 'to_email' || key === 'subject' || key === 'message')
        .map(([key, value]) => ({
            key,value
        })));
  }, [data]);

  const handleSendMail = async () => {
    if(!sendToMail){
      console.log('to email blank');
      setError('* To Email is blank')
      return;
    }
    setError('');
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
  console.log('attached files ', attachFiles);
  const handleOnChangeFile = (event) => {
    console.log('event ', event);
    // const files = [...attachFiles];
    if(event.target.checked){
      attachFiles[event.target.name] = event.target.value;
    }
    else{
      delete attachFiles[event.target.name];
    }
    console.log('files ', attachFiles);

    setAttachFiles(attachFiles);
  }

  return (
      <>
      <div className="wml-forward-popup popup-overlay">
        <Modal
          disabledOkButton={false}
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
                <span className="wml-font-bold wml-w-4/12">Include Attachments</span>
                {/* <input type="checkbox" className="text wml-w-3/5" onChange={(event) =>
                setIncludeAttachment(event.target.value)} /> */}
                <div className="wml-flex wml-flex-col wml-gap-2.5 wml-w-8/12">
                {
                  data?.dataFile.map((file) => 
                  <>
                    {
                      file.exist && (
                        <div className="wml-flex wml-items-center wml-gap-2.5">
                          <input type="checkbox" className="wml-checkbox" value={file.path} id={file.name} name={file.name} onChange={(event) => handleOnChangeFile(event)} />
                          <label htmlFor={file.name}> {file.name}</label>
                          </div>
                      )
                    }
                    {
                      !file.exist && (
                        <div className="wml-flex wml-items-center wml-gap-2.5">
                          <span className="wml-text-red-600">X</span>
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
          {
            error && (
              <div className="wml-text-red-600">{error}</div>
            )
          }
        </Modal>
      </div>
      </>
  )
}

export default MailForward;