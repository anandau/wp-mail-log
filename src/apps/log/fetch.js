
const fetchLogs = async () => {
  const {rest_url} = WmlGlobalVar;
  const wml_logs =  fetch(`${rest_url}wml/v1/wml_logs`, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-WP-Nonce': WmlGlobalVar.nonce,
    },
    body: JSON.stringify(),
  }).then(response => {
    if (!response.ok) {
      throw new Error(`HTTP error! status: ${response.status}`);
    } else {
      return response.json();
    }
  }).then(data => {console.log(data)});
}

// const fetchLogs = async () => {
//   return "Hello";
// }


export default fetchLogs;