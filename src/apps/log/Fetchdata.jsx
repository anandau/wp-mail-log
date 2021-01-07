import React, { Component } from "react";
import fetch from "./fetch";
class FetchData extends Component{

    // fetchData ()  {
    //     const {rest_url} = WmlGlobalVar;
    //     const logs = await fetch(`${rest_url}wml/v1/wml_logs`, {
    //         method: 'POST',
    //         headers: {
    //           Accept: 'application/json',
    //           'Content-Type': 'application/json',
    //           'X-WP-Nonce': WmlGlobalVar.nonce,
    //         },
    //         body: JSON.stringify({hi : 'hi'}),
    //       }).then (res => res.json()).then(data => {
    //         console.log({data});
    //     });
    // }
    
    componentDidMount (){
        fetch();
    }

    render(){
        return(
            <div>Hello!</div>
        )
    }
}
export default FetchData;