import React, { Component } from "react";
import { fetchLogs } from "./fetch";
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
    // const data = await fetchLogs();
    // console.log(data);
    // const props = {};
    // props["pageIndex"] = this.props.pageIndex;
    // props["pageSize"] = this.props.pageSize;
    // console.log(JSON.stringify(props));
    // this.setState({ loading: true });
    // const { rest_url } = WmlGlobalVar;
    // const logs = await fetch(`${rest_url}wml/v1/wml_logs`, {
    //   method: "POST",
    //   headers: {
    //     Accept: "application/json",
    //     "Content-Type": "application/json",
    //     "X-WP-Nonce": WmlGlobalVar.nonce,
    //   },
    //   body: JSON.stringify(props),
    // });
    // const data = await logs.json();
    // this.setState({ logEntries: data }, () => {
    //   if (data && data !== "undefined") {
    //     //console.log(data);
    //     this.props.loadData(data);
    //   }
    // });
    // this.setState({ loading: false });
  }

  componentDidMount() {
    this.getEntries();
  }

  render() {
    const { logEntries, loading } = this.state;
    return <div>{loading ? <div>loading...</div> : <div>data</div>}</div>;
  }
}
export default FetchData;
