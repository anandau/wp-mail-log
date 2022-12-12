import React, { useState, useEffect } from "react";
import Modal from "../shared/Modal";
import { sendMail } from "./fetch";

function MailForward({ data, setOpen, showForwardPopup, onCancel, handleRefresh }) {
  
  const [sendToMail, setSendToMail] = useState('');
  const [includeAttachment, setIncludeAttachment] = useState(true);
  const [isLoading, setIsLoading] = useState(false);
  const [fileAttached, setFileAttached] = useState([]);
  
  const [mailData, setMailData] = useState([]);

  useEffect(() => {
    setMailData(Object.entries(data).filter(([key, value]) =>
        key === 'to_email' || key === 'subject' || key === 'message')
        .map(([key, value]) => ({
            key,value
        })));
  }, [data]);

  const handleSendMail = async () => {
    setIsLoading(true);
    data['to_email'] = sendToMail;
    // const sendData = {};
    // sendData['id'] = data['id'];
    // sendData['to_email'] = sendToMail;
    // sendData['type'] = 'forward';
    // sendData['includeAttachment'] = includeAttachment;
    // sendData['fileAttached'] = fileAttached;
    
    const form_data = new FormData();
    form_data.append('id', data['id']);
    form_data.append('to_email', sendToMail);
    form_data.append('type', 'forward');
    form_data.append('includeAttachment', includeAttachment);

    Object.keys(fileAttached).forEach((key) => {
      form_data.append('file '+ key, fileAttached[key]);
    });

    const response = await sendMail(form_data);
    setIsLoading(false);
    onCancel(false);
    handleRefresh();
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
            <span className="wml-font-bold wml-w-2/5">To</span>
            <input type="text" className="text wml-w-3/5" onChange={(event) => setSendToMail(event.target.value)} />
          </div>
          {
            data?.attachments === 'true' && (
              <>
              <div className="wml-flex wml-justify-left wml-items-center wml-mt-4 wml-gap-4">
                <span className="wml-font-bold wml-w-2/5">Include Attachments</span>
                <input type="checkbox" className="text wml-w-3/5" onChange={(event) =>
                setIncludeAttachment(event.target.value)} />
              </div>
              <div className="wml-flex wml-justify-left wml-items-center wml-mt-4 wml-mb-4 wml-gap-4">
                <span className="wml-font-bold wml-w-2/5">Attach File</span>
                <input type="file" className="text wml-w-3/5" multiple onChange={(event) =>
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