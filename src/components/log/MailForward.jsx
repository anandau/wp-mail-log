import React, { useState, useEffect } from "react";
import Modal from "../shared/Modal";
import { sendMail } from "./fetch";

function MailForward({ data, setOpen, showForwardPopup, onCancel, handleRefresh }) {
  
  const [sendToMail, setSendToMail] = useState('');
  const [isLoading, setIsLoading] = useState(false);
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
    const sendData = {};
    sendData['id'] = data['id'];
    sendData['to_email'] = sendToMail;
    sendData['type'] = 'forward';
    
    const response = await sendMail(sendData);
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
        >
          <div className="wml-flex wml-justify-left wml-items-center">
            <span className="wml-font-bold wml-mr-6">To</span>
            <input type="text" className="text wml-w-full" onChange={(event) => setSendToMail(event.target.value)} />
        </div>
        </Modal>
      </div>
      </>
  )
}

export default MailForward;