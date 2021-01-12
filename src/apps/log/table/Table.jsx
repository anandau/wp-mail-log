import React, { useState } from "react";
import { useTable } from "react-table";
import "./table.scss";
import { ReactTable } from "wpvibes-components";
import { fetchLogs } from "../fetch";

function Table(props) {
  const { loading, setLoading } = useState(false);
  const { columns, data, totalRows } = props;
  const [pageSize, setPageSize] = useState(5);
  const initalControlledPageCount = Math.ceil(totalRows / pageSize);
  const [controlledPageCount, setControlledPageCount] = useState(
    initalControlledPageCount
  );
  // const {
  //   getTableProps,
  //   getTableBodyProps,
  //   rows,
  //   prepareRow,
  //   headerGroups,
  // } = useTable({
  //   columns,
  //   data,
  // });

  // console.log({ columns });
  // console.log({ data });
  async function fetchData({ pageIndex, pageSize }) {
    console.log("PageIndex", pageIndex);
    setPageSize(pageSize);
    setControlledPageCount(Math.ceil(totalRows / pageSize));
    // const params = {
    //   pageSize: pageSize,
    //   pageIndex: pageIndex,
    // };

    //const data = props.getData(params);
    // const data = await fetchLogs();
    // console.log("fetch file", data);
  }

  console.log({ columns });
  return (
    <div style={{ background: "white" }}>
      <ReactTable
        columns={columns}
        data={data}
        isManualPagination={true}
        controlledPageCount={controlledPageCount}
        fetchData={({ pageIndex, pageSize }) =>
          props.getData(pageIndex, pageSize)
        }
        onRowSelected={function noRefCheck() {}}
      />

      {/* ----------------- */}
      {/* <table className="mytable" {...getTableProps()}>
        <thead>
          {headerGroups.map((headerGroup) => (
            <tr {...headerGroup.getHeaderGroupProps()}>
              {headerGroup.headers.map((column) => (
                <th {...column.getHeaderProps()}>{column.render("Header")}</th>
              ))}
            </tr>
          ))}
        </thead>
        <tbody {...getTableBodyProps()}>
          {rows.map((row, i) => {
            prepareRow(row);
            return (
              <tr {...row.getRowProps()}>
                {row.cells.map((cell) => {
                  return (
                    <td {...cell.getCellProps()}>{cell.render("Cell")}</td>
                  );
                })}
              </tr>
            );
          })}
        </tbody>
      </table> */}
    </div>
  );
}
export default Table;
