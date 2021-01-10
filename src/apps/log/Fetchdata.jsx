import React, { Component } from "react";
// import fetch from "./fetch";
class FetchData extends Component {
  constructor() {
    super();
    this.getEntries = this.getEntries.bind(this);
    this.state = {
      loading: false,
      logEntries: [],
    };
  }

  loadEntries() {
    this.loadData(this.state.logEntries);
  }

  async getEntries() {
    this.setState({ loading: true });
    const { rest_url } = WmlGlobalVar;
    const logs = await fetch(`${rest_url}wml/v1/wml_logs`, {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-WP-Nonce": WmlGlobalVar.nonce,
      },
      body: JSON.stringify(),
    });
    const data = await logs.json();
    this.setState({ logEntries: data }, () => {
      console.log({ data });
      if (data && data !== "undefined") {
        this.props.loadData(data);
      }
    });
    this.setState({ loading: false });
  }

  componentDidMount() {
    this.getEntries();
  }

  render() {
    const { logEntries, loading } = this.state;
    //console.log(logEntries);
    return <div>{loading ? <div>loading...</div> : <div>data</div>}</div>;
  }
}
export default FetchData;
