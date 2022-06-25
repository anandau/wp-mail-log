import React, { useState, useEffect } from "react";

function MailForward({ data, onInputChange }) {
    
    const [mailData, setMailData] = useState([]);
    useEffect(() => {

        setMailData(Object.entries(data).filter(([key, value]) =>
            key === 'to_email' || key === 'subject' || key === 'message')
            .map(([key, value]) => ({
                key,value
            })));
    }, [data]);

    return (
        <>
            <div className="wml-flex wml-justify-left wml-items-center">
                <span className="wml-font-bold wml-mr-6">To</span>
                <input type="text" className="text wml-w-full" onChange={(event) => onInputChange(event.target.value)} />
		    </div>
        </>
    )
}

export default MailForward;