import React, { useState, useEffect } from "react";
import Modal from "../shared/Modal";
import { sendMail } from "./fetch";

function MailResend({ data, setOpen, showResendPopup, onCancel }) {
    
    const [mailHeader, setMailHeader] = useState([]);
    
    const [toEmail, setToEmail] = useState([]);
    const [ccEmail, setCCEmail] = useState([]);
    const [bccEmail, setBCCEmail] = useState([]);

    const [sendCCToEmails, setSendCCToEmails] = useState([]);
    const [sendBCCToEmails, setSendBCCToEmails] = useState([]);
    const [sendToEmails, setSendToEmails] = useState([]);

    useEffect(() => {
        console.log('data get ', data);
        setToEmail(data['to_email'].split(','));
        const header = data['headers'].split(/\r?\n/);
        var mailHeader1 = [];
        var mailHeader2 = {};
        header.forEach((h) => {
            if (h !== '') {
                var split = h.split(':');
                mailHeader1[split[0].trim()] = split[1].trim();   
                mailHeader2[split[0].trim()] = split[1].trim();   
            }
        })
        setMailHeader(mailHeader1);
        setCCEmail(mailHeader1['Cc']?.split(','));
        setBCCEmail(mailHeader1['Bcc']?.split(','));

        setSendCCToEmails(mailHeader1['Cc']?.split(','));
        setSendBCCToEmails(mailHeader1['Bcc']?.split(','));
        setSendToEmails(data['to_email'].split(','));
    }, [data]);
    
    const onCheckChange = (event) => {
        var emails = sendToEmails;
        if (event.target.checked) {
            emails.push(event.target.id);
        } else {
            emails = emails.filter(e => e.trim() !== event.target.id);
        }
        setSendToEmails(emails);
    }
    const onCheckChangeCC = (event) => {
        var emails = sendCCToEmails;
        if (event.target.checked) {
            emails.push(event.target.id);
        } else {
            emails = emails.filter(e => e.trim() !== event.target.id);
        }
        setSendCCToEmails(emails);
    }
    const onCheckChangeBCC = (event) => {
        var emails = sendBCCToEmails;
        if (event.target.checked) {
            emails.push(event.target.id);
        } else {
            emails = emails.filter(e => e.trim() !== event.target.id);
        }
        setSendBCCToEmails(emails);
    }

    const handleSendMail = async () => {
        data['to_email'] = sendToEmails;
        mailHeader['Cc'] = sendCCToEmails;
        mailHeader['Bcc'] = sendBCCToEmails;
        
        var str = '';
        Object.keys(mailHeader).forEach(k => {
            console.log('k ', k, ' value ', mailHeader[k].length)
            if (mailHeader[k].length) {
                str += `${k}: ${mailHeader[k]} \n`                
            }
        })
        console.log('header before ', data.headers);
        data.headers = str;
        // console.log('final str a ', str);
        console.log('final header ', data.headers);
        // const response = await sendMail(data);
        onCancel(false);
    }
    return (
        <>
            <div className="wml-delete-popup popup-overlay">
                <Modal
                    disabledOkButton={false}
                    title="Mail Resend"
                    description={""}
                    open={showResendPopup}
                    setOpen={setOpen}
                    onOkClick={handleSendMail}
                    okBtnText="Resend"
                    modalType="confirm"
                    onCancel={() => { onCancel(false) }}
                >
                    {
                        toEmail?.map((mail) => (
                            <div className="wml-flex wml-justify-center wml-items-center">
                                <input
                                    id={mail.trim()}
                                    name={mail.trim()}
                                    type="checkbox"
                                    defaultChecked={true}
                                    onChange={(event) => onCheckChange(event)}
                                />
                                <label htmlFor={mail} >{mail}</label>
                            </div>
                        ))
                    }
                    {
                        ccEmail && <div>CC Email</div>
                    }
                    {
                        ccEmail?.map((mail) => (
                            <div className="wml-flex wml-justify-center wml-items-center">
                                <input
                                    id={mail.trim()}
                                    name={mail.trim()}
                                    type="checkbox"
                                    defaultChecked={true}
                                    onChange={(event) => onCheckChangeCC(event)}
                                />
                                <label htmlFor={mail} >{mail}</label>
                            </div>
                        ))
                    }
                    {
                        ccEmail && <div>BCC Email</div>
                    }
                    {
                        bccEmail?.map((mail) => (
                            <div className="wml-flex wml-justify-center wml-items-center">
                                <input
                                    id={mail.trim()}
                                    name={mail.trim()}
                                    type="checkbox"
                                    defaultChecked={true}
                                    onChange={(event) => onCheckChangeBCC(event)}
                                />
                                <label htmlFor={mail} >{mail}</label>
                            </div>
                        ))
                    }
                </Modal>
            </div>
            
        </>
    )
}

export default MailResend;