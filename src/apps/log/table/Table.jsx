import React from "react";
import { useTable } from "react-table";
import "./table.scss";
import { ReactTable } from "wpvibes-components";

function Table(props) {
  const { columns, data } = props;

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

  return (
    <div style={{ background: "white" }}>
      <ReactTable
        columns={columns}
        data={data}
        fetchData={function noRefCheck() {}}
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
