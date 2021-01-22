import React, { useState, useEffect } from "react";

function SubComponent({ rowDetails, showRawHtml, getChecked }) {
  const [rowData, setRowData] = useState(rowDetails);
  const [data, setData] = useState();

  useEffect(() => {
    const original = rowDetails.row.original;
    const row = [];
    const c = getChecked();
    console.log({ c });
    Object.entries(original).forEach(([key, value]) => {
      row.push({
        label: key
          .replace(/^./, (str) => str.toUpperCase())
          .replace(/_{1,}/g, " "),
        value: showRawHtml ? value : value.replace(/(<([^>]+)>)/gi, ""),
      });
    });
    setData(row);
  }, [rowData]);

  console.log({ data });

  if (!data) {
    return <></>;
  }
  return (
    <table>
      <tbody>
        {data.map(({ label, value }) => {
          return (
            <tr>
              <td className="wpvibes-sub-component-key">{label}</td>
              <td className="wpvibes-sub-component-value">{value}</td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}

export default SubComponent;
