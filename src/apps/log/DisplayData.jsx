import React from "react";
import Table from "./Table";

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
        Header: col
          .replace(/^./, (str) => str.toUpperCase())
          .replace(/_{1,}/g, " "),
        accessor: col,
      })
    );
    console.log({ tableCols });
    tableCols.length > 0 &&
      this.setState({ tableCols }, () => {
        console.log(this.state);
      });
  }

  render() {
    const tableColumns = [];
    const { data } = this.props;
    const columns = this.state.tableCols;
    return (
      <>
        <p>Display Table</p>
        <Table columns={columns} data={this.props.data} />
      </>
    );
  }
}
export default DisplayData;
