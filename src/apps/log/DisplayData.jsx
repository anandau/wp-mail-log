import React from "react";
import ReactDOM from "react-dom";

class DisplayData extends React.Component {
  constructor() {
    super();
    this.state = {
      columns: [],
      data: [],
    };
  }

  componentDidMount() {
    let cols = this.props.data.columns;
    let tableColums = [];
    if (cols.length > 0) {
      cols.map((col) => tableColums.push({ Header: key, accessor: key }));
      this.setState({ state: tableColums });
    }
  }
  render() {
    const tableColumns = [];

    return (
      <>
        {console.log(this.state)}
        <p>Display Table</p>
      </>
    );
  }
}
export default DisplayData;
