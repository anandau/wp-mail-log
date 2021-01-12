import { data } from "autoprefixer";
import React from "react";
import ReactDOM from "react-dom";
import FetchData from "./Fetchdata";
import DisplayData from "./DisplayData";

class Main extends React.Component {
  constructor() {
    super();
    this.state = {
      loader: true,
      data: [],
      pageSize: 5,
      pageIndex: 0,
    };
    this.loadData = this.loadData.bind(this);
    this.extractColumns = this.extractColumns.bind(this);
  }
  loadData(entries) {
    const data = { ...this.state.data };
    this.setState({ data: entries });
    //console.log("Adding Data", entries);
  }
  componentDidMount() {
    //this.loadData();
  }

  extractColumns() {
    //console.log(this.state.data);
    // const logEntry = { ...this.state.data[0] };
    // const cols = [];
    // Object.keys(logEntry).map((key) => (cols[key] = key.toUpperCase()));
    // console.table(cols);
    // return cols;
  }
  render() {
    return (
      <>
        <FetchData
          loadData={this.loadData}
          pageSize={this.state.pageSize}
          pageIndex={this.state.pageIndex}
        ></FetchData>
        {/* {typeof this.state.data != "undefined" && typeof this.state.data != null
          ? this.extractColumns()
          : console.log("Empty")} */}

        {Object.keys(this.state.data).length > 0 && (
          <DisplayData
            columns={this.state.data.columns}
            data={this.state.data.data}
            totalRows={this.state.data.totalRows}
          />
        )}
      </>
    );
  }
}
export default Main;
