import { data } from "autoprefixer";
import React, { useEffect, useState } from "react";
import ReactDOM from "react-dom";
import FetchData from "./Fetchdata";
import DisplayData from "./DisplayData";
import { fetchLogs } from "./fetch";
import Table from "./table/Table";
import { ReactTable, DatePicker, Popover, Button } from "wpvibes-components";

function Main() {
  const [columns, setColumns] = useState([]);
  const [data, setData] = useState([]);
  const [pages, setPage] = useState([]);
  const [startDate, setStartDate] = useState("");
  const [endDate, setEndDate] = useState("");
  const [isOpen, setOpen] = useState(false);
  const [pageSize, setPageSize] = useState(5);
  const [pageIndex, setPageIndex] = useState(0);

  const getData = async (pageIndex = 0, pageSize = 5) => {
    setPageSize(pageSize);
    setPageIndex(pageIndex);
    const params = {
      pageSize: pageSize,
      pageIndex: pageIndex,
      startDate: startDate,
      endDate: endDate,
    };
    const entries = await fetchLogs(params);
    const { columns: cols, data, totalRows } = entries;

    setColumns(
      cols.map((col) => {
        return {
          key: col,
          label: col
            .replace(/^./, (str) => str.toUpperCase())
            .replace(/_{1,}/g, " "),
        };
      })
    );

    setData(data);

    setPage(Math.ceil(totalRows / pageSize));
    //setTableCols(entries.columns);
    // const tableCols = [];
    // cols.map((col) =>
    //   tableCols.push({
    //     label: col
    //       .replace(/^./, (str) => str.toUpperCase())
    //       .replace(/_{1,}/g, " "),
    //     key: col,
    //   })
    // );

    //console.log({ entries });
  };

  const setDates = (range) => {
    const startDateString = range.selection.startDate;
    const endDateString = range.selection.endDate;
    let startDate = new Date(startDateString);
    startDate = startDate.toLocaleDateString();
    startDate = startDate.split("/").reverse().join("-");
    let endDate = new Date(endDateString);
    endDate = endDate.toLocaleDateString();
    endDate = endDate.split("/").reverse().join("-");
    setStartDate(startDate);
    setEndDate(endDate);
    // const dadfa = new Date(startDateMili);
    // console.log("Start Date", dadfa.toLocaleDateString());
    // console.log("End Date", Date.parse(endDate));
  };

  const handleClick = () => {
    setOpen(!isOpen);
  };

  const handleApplyClick = () => {
    setOpen(!isOpen);
    getData(pageIndex, pageSize);
  };

  useEffect(() => {}, [columns]);
  return (
    <>
      <div className="wml-control-wrapper">
        <div className="fv-datePicker-wrapper">
          <Popover
            onVisibilityChange={() => handleClick()}
            isOpen={isOpen}
            trigger={["click"]}
            text={"Date Filter"}
            content={
              <>
                <DatePicker onChange={(range) => setDates(range)} />
                <div
                  className="buttons-wrap"
                  style={{ display: "flex", justifyContent: "center" }}
                >
                  <Button
                    onClick={() => handleApplyClick()}
                    size="medium"
                    variant="primary"
                  >
                    Apply
                  </Button>
                  <Button onClick={() => handleClick()} size="medium">
                    Cancel
                  </Button>
                </div>
              </>
            }
          />
        </div>
      </div>
      <ReactTable
        columns={columns}
        data={data}
        isLoading={data.length <= 0}
        isManualPagination={true}
        controlledPageCount={pages}
        fetchData={({ pageIndex, pageSize }) => getData(pageIndex, pageSize)}
        initialPageIndex={0}
      />
    </>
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
