import React, { useEffect, useState } from "react";
import Table from "./table/Table";

// function DisplayData(props) {
//   console.log({ props });
//   const [columns, setColumns] = useState([]);

//   useEffect(() => {
//     console.log("effect", props.columns);

//     setColumns((prevColumns) => {
//       return props.columns.map((column) => {
//         return {
//           key: column,
//           label: column,
//         };
//       });
//     });
//   }, [props.columns]);

//   console.log({ columns });

//   return columns.length > 0 && <Table columns={columns} data={props.data} />;
// }

//export default DisplayData;

class DisplayData extends React.Component {
  constructor() {
    super();
    this.state = {
      tableCols: [],
      data: [],
    };
  }

  componentDidMount() {
    let cols = this.props.columns;
    console.log(cols);
    const tableCols = [];
    cols.map((col) =>
      tableCols.push({
        label: col
          .replace(/^./, (str) => str.toUpperCase())
          .replace(/_{1,}/g, " "),
        key: col,
      })
    );

    //console.log({ tableCols });

    this.setState({ tableCols }, () => {
      //console.log(this.state.tableCols);
      this.forceUpdate();
    });
  }

  render() {
    const tableColumns = [];
    //console.log(this.props);
    const { data, totalRows } = this.props;
    const columns = this.state.tableCols;
    //console.log("render");
    return (
      columns.length > 0 && (
        <Table
          columns={columns}
          data={data}
          totalRows={totalRows}
          getData={this.props.getData}
        />
      )
    );
    // return (
    //   <>
    //     <Table columns={columns} data={this.props.data} />
    //   </>
    // );
  }
}
export default DisplayData;
