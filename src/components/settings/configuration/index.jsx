import React, { useEffect, useState } from 'react';
import { Button, Toggle, Switcher } from 'wpvibes-components';

const Configuration = () => {
    const saveSettings = async () => {
        console.log('saved');
        setLoading(true);
        const res = await fetch(
            `${WmlGlobalVar.rest_url}wml/v1/settings`,
            {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': WmlGlobalVar.nonce,
                },
                body: JSON.stringify({
                    deleteLogs,
                    deleteDays,
                    callback: 'wml_save_config',
                }),
            }
        );
        const data = await res.json();
        if (data.status === 'success') {
            setLoading(false);
        } else {
            // TODO: do a error handling here.
        }
    }
    const [deleteDays, setDeleteDays] = useState(WmlGlobalVar.settings.deleteDays);
    const [deleteLogs, setDeleteLogs] = useState(WmlGlobalVar.settings.deleteLogs);
    const [loading, setLoading] = useState(false);

    return [
        <form method="POST">
            <div className="configuration-wrapper">
                <div className="wml-control-wrapper">
                    <span className="labels">
                        Auto Delete Logs
					</span>
                    <Toggle
                        name="deleteLogs"
                        defaultChecked={deleteLogs}
                        onChange={(event) => setDeleteLogs(event.checked)}
                    />
                </div>
                {
                    deleteLogs && (
                        <div className="wml-control-wrapper">
                            <span className="labels">
                                Keep log for
                                </span>
                            <input
                                onChange={(e) =>
                                    setDeleteDays(e.target.value)}
                                onKeyPress={(e) =>
                                    e.key === 'Enter' &&
                                    e.preventDefault()
                                }
                                type="number"
                                defaultValue={
                                    deleteDays
                                }
                            />
                            <span
                                style={{
                                    color: 'grey',
                                    marginLeft: '4px',
                                }}
                            >
                                Days
                                </span>
                        </div>
                    )
                }

                <div className="wml-control-wrapper">
                    <Button
                        text="Save Changes"
                        // iconBefore={<AiOutlineDelete />}
                        // disabled={disabled}
                        isLoading={loading}
                        size="medium"
                        children="Save Settings"
                        buttonType="primary"
                        onClick={() => {
                            saveSettings();
                        }}
                    />
                </div>
            </div>
        </form>
    ]
}

export default Configuration;