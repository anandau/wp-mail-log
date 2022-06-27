import React, { useState, useEffect } from "react";
import Modal from "../shared/Modal";
import { sendMail } from "./fetch";

function MailResend({ data, setOpen, showResendPopup, onCancel }) {
    
    const mailData = { ...data };
    const [mailHeader, setMailHeader] = useState([]);
    
    const [toEmail, setToEmail] = useState([]);
    const [ccEmail, setCCEmail] = useState([]);
    const [bccEmail, setBCCEmail] = useState([]);

    const [sendCCToEmails, setSendCCToEmails] = useState([]);
    const [sendBCCToEmails, setSendBCCToEmails] = useState([]);
    const [sendToEmails, setSendToEmails] = useState([]);

    useEffect(() => {
        setToEmail(data['to_email'].split(','));
        const header = data['headers'].split(/\r?\n/);
        var mailHeaderUpdate = [];
        header.forEach((h) => {
            if (h !== '') {
                var split = h.split(':');
                mailHeaderUpdate[split[0].trim()] = split[1].trim(); 
            }
        })
        setMailHeader(mailHeaderUpdate);
        setCCEmail(mailHeaderUpdate['Cc']?.split(','));
        setBCCEmail(mailHeaderUpdate['Bcc']?.split(','));

        setSendCCToEmails(mailHeaderUpdate['Cc']?.split(','));
        setSendBCCToEmails(mailHeaderUpdate['Bcc']?.split(','));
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
        
        mailData['to_email'] = sendToEmails;
        mailHeader['Cc'] = sendCCToEmails;
        mailHeader['Bcc'] = sendBCCToEmails;

        var str = '';
        Object.keys(mailHeader).forEach(k => {
            if (mailHeader[k].length) {
                str += `${k}: ${mailHeader[k]} \n`;
            }
        })
        mailData.headers = str;
        console.log('mail data ', mailData);
        // const response = await sendMail(mailData);
        // console.log('respnse ', response);
        if (response) {
            onCancel(false);            
        }
    }

    const RenderMailList = ({item, type, onChange}) => {
        console.log('item ', item);
        return (
            <>
                <div className="wml-mail-wrapper">
                    
                        {
                            item && <div className="wml-mail-label wml-w-1/3">{ type }</div>
                    }
                    <div className="wml-mail-items">
                        {
                            item?.map((mail, key) => (
                                <>
                                {
                                    key !== 0 && <div className="wml-inline-flex wml-w-1/3"></div>
                                }
                                <div className="wml-mail-item wml-items-center wml-inline-flex wml-w-1/2">
                                    <input
                                        id={mail.trim()}
                                        name={mail.trim()}
                                        type="checkbox"
                                        onChange={(event) => onChange(event)}
                                    />
                                    <label htmlFor={mail} >{mail}</label>
                                </div>
                                </>
                            ))
                        }
                    </div>
                </div>
            </>
        );
    }
    return (
        <>
            <div className="wml-resend-popup popup-overlay">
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
                    <div className="wml-mail-wrapper wml-flex">
                    {
                        toEmail && <div className="wml-mail-label wml-w-1/3">To Email</div>
                            }
                            <div className="wml-mail-items">
                        {
                            toEmail?.map((mail) => (
                                <>
                                    <div className=" wml-mail-item wml-inline-flex wml-items-center wml-w-full">
                                        <input
                                            id={mail.trim()}
                                            name={mail.trim()}
                                            type="checkbox"
                                            defaultChecked={true}
                                            onChange={(event) => onCheckChange(event)}
                                            className="wml-mt-0"
                                        />
                                        <label htmlFor={mail} >{mail}</label>
                                    </div>
                                </>
                            ))
                            }
                            </div>
                            </div>
                        <div className={`wml-mail-wrapper wml-flex ${ccEmail ? 'wml-my-3' : ''}`}>
                    {
                        ccEmail && <div className="wml-mail-label wml-w-1/3">CC Email</div>
                        }
                        <div className="wml-mail-items">
                    {
                        ccEmail?.map((mail, key) => (
                            <>
                                
                            <div className="wml-items-center">
                                <input
                                    id={mail.trim()}
                                    name={mail.trim()}
                                    type="checkbox"
                                    defaultChecked={true}
                                    onChange={(event) => onCheckChangeCC(event)}
                                    className="wml-mt-0"
                                />
                                <label htmlFor={mail} >{mail.trim()}</label>
                            </div>
                            </>
                        ))
                        }
                        </div>
                        </div>
                        <div className={`wml-mail-wrapper wml-flex ${bccEmail ? 'wml-my-3' : ''}`}>
                            {
                                
                        bccEmail && ( <><div className="wml-mail-label wml-w-1/3">BCC Email</div></>)
                            }
                            <div className="wml-mail-items">
                        {
                            bccEmail?.map((mail, key) => (
                                <>
                                    <div className="">
                                        <input
                                            id={mail.trim()}
                                            name={mail.trim()}
                                            type="checkbox"
                                            defaultChecked={true}
                                            onChange={(event) => onCheckChangeBCC(event)}
                                            className="wml-mt-0"
                                        />
                                        <label htmlFor={mail} >{mail.trim()}</label>
                                    </div>
                                </>
                            ))
                                }
                            </div>
                            </div>
                </Modal>
            </div>
            
        </>
    )
}

export default MailResend;