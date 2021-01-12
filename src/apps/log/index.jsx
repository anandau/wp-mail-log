import { data } from "autoprefixer";
import React, { useState } from "react";
import ReactDOM from "react-dom";
import FetchData from "./Fetchdata";
import DisplayData from "./DisplayData";
import { fetchLogs } from "./fetch";
import Table from "./table/Table";

function Main() {
  const [columns, setColumns] = useState([]);
  const [data, setData] = useState([]);
  const getData = async (pageIndex, pageSize) => {
    console.log("Pagesize", pageSize, "pageIndex", pageIndex);
    const params = {
      pageSize: pageSize,
      pageIndex: pageIndex,
    };
    const entries = await fetchLogs(params);
    console.log(entries);
    const { columns: cols, data } = entries;
    setData(data);
    //setTableCols(entries.columns);
    const tableCols = [];
    cols.map((col) =>
      tableCols.push({
        label: col
          .replace(/^./, (str) => str.toUpperCase())
          .replace(/_{1,}/g, " "),
        key: col,
      })
    );
    setColumns(tableCols);
    console.log({ entries });
  };

  const setTableCols = (cols) => {
    const tableCols = [];
    cols.map((col) =>
      tableCols.push({
        label: col
          .replace(/^./, (str) => str.toUpperCase())
          .replace(/_{1,}/g, " "),
        key: col,
      })
    );
    setColumns(tableCols);
  };

  return (
    columns.length > 0 && (
      <Table columns={columns} data={data} totalRows={10} getData={getData} />
    )
  );
}

export default Main;

// class Main extends React.Component {
//   constructor() {
//     super();
//     this.state = {
//       entries: [],
//       columns: [],
//       pageSize: 5,
//       pageIndex: 0,
//     };
//     this.loadData = this.loadData.bind(this);
//     this.setTableCols = this.setTableCols.bind(this);
//     //this.getData = this.getData.bind(this);
//     this.extractColumns = this.extractColumns.bind(this);
//   }

//   async getData(pageSize, pageIndex) {
//     console.log("Pagesize", pageSize, "pageIndex", pageIndex);
//     const params = {
//       pageSize: pageSize,
//       pageIndex: pageIndex,
//     };
//     const entries = await fetchLogs(params);

//     //this.setTableCols(entries.columns);
//     if (data && data !== undefined) {
//       this.setState({ entries });
//     }
//     //console.log(this.state);
//   }

//   setTableCols(cols) {
//     const tableCols = [];
//     cols.map((col) =>
//       tableCols.push({
//         label: col
//           .replace(/^./, (str) => str.toUpperCase())
//           .replace(/_{1,}/g, " "),
//         key: col,
//       })
//     );
//     this.setState({ columns: tableCols });
//   }

//   loadData(entries) {
//     const data = { ...this.state.data };
//     this.setState({ data: entries });
//     //console.log("Adding Data", entries);
//   }
//   componentDidMount() {
//     //this.getData();
//   }

//   extractColumns() {
//     //console.log(this.state.data);
//     // const logEntry = { ...this.state.data[0] };
//     // const cols = [];
//     // Object.keys(logEntry).map((key) => (cols[key] = key.toUpperCase()));
//     // console.table(cols);
//     // return cols;
//   }
//   render() {
//     //console.log(this.state);
//     return (
//       <>
//         <Table
//           columns={this.state.columns}
//           data={this.state.entries.data}
//           totalRows={this.state.entries.totalRows}
//           getData={this.getData}
//         />
//         {/* <FetchData
//           loadData={this.loadData}
//           pageSize={this.state.pageSize}
//           pageIndex={this.state.pageIndex}
//         ></FetchData> */}
//         {/* {typeof this.state.data != "undefined" && typeof this.state.data != null
//           ? this.extractColumns()
//           : console.log("Empty")} */}
//         {/* <DisplayData
//           columns={this.state.entries.columns}
//           data={this.state.entries.data}
//           totalRows={this.state.entries.totalRows}
//           getData={this.getData}
//         /> */}
//         {/* {Object.keys(this.state.entries).length > 0 && (

//         )} */}
//       </>
//     );
//   }
// }
// export default Main;
