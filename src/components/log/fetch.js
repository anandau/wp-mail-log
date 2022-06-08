
const fetchData = async (params) => {
  const {rest_url} = WmlGlobalVar;
  const wml_logs =  fetch(`${rest_url}wml/v1/wml_logs`, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-WP-Nonce': WmlGlobalVar.nonce,
    },
    body: JSON.stringify(params),
  }).then(response => {
    if (!response.ok) {
      throw new Error(`HTTP error! status: ${response.status}`);
    } else {
      return response.json();
    }
  });
  return wml_logs;
}

export const fetchLogs = (params) => {
  
  return fetchData(params);
};

export const sendMail = (params) => {
  const { rest_url } = WmlGlobalVar;
  // const headersParam = params['headers'].split(/\r?\n/);
  // const headers1 = {
  //   'Accept': 'application/json',
  //   'X-WP-Nonce': WmlGlobalVar.nonce
  // };
  // headersParam.forEach((key) => {
  //   if (key !== '') {
  //     headers1[key.split(':')[0].trim()] = key.split(':')[1].trim();
  //   }
  // });
  const wml_logs =  fetch(`${rest_url}wml/v1/send_mail`, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-WP-Nonce': WmlGlobalVar.nonce,
    },
    body: JSON.stringify(params),
  }).then(response => {
    console.log('response ', response);
    if (!response.ok) {
      throw new Error(`HTTP error! status: ${response.status}`);
    } else {
      return response.json();
    }
  });
  return wml_logs;
}

export default fetchLogs;