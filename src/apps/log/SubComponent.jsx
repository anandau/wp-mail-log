import React, { useState, useEffect } from "react";

function SubComponent({ rowDetails, showRawHtml, getChecked }) {
  const [rowData, setRowData] = useState(rowDetails);
  const [data, setData] = useState();

  useEffect(() => {
    const original = rowDetails.row.original;
    console.log(original);
    const row = [];
    const c = getChecked();
    console.log({ c });
    Object.entries(original).forEach(([key, value]) => {
      row.push({
        label: key
          .replace(/^./, (str) => str.toUpperCase())
          .replace(/_{1,}/g, " "),
        value: value,
        //value: showRawHtml ? value : value.replace(/(<([^>]+)>)/gi, ""),
        // <div dangerouslySetInnerHTML={{ __html: '<h1>This text is set using dangerouslySetInnerHTML</h1>'}}>
      });
    });
    setData(row);
  }, [rowData]);

  console.log({ data });

  if (!data) {
    return <></>;
  }
  const renderValueCol = (label, value) => {
    if ("Message" === label) {
      if (!showRawHtml) {
        return (
          <td
            className="wpvibes-sub-component-value"
            dangerouslySetInnerHTML={{ __html: value }}
          ></td>
        );
      } else {
        return (
          <td className="wpvibes-sub-component-value">
            <pre>{value}</pre>
          </td>
        );
      }
    } else {
      return <td className="wpvibes-sub-component-value">{value}</td>;
    }
  };
  return (
    <table>
      <tbody>
        {data.map(({ label, value }) => {
          return (
            <tr>
              <td className="wpvibes-sub-component-key">{label}</td>
              {renderValueCol(label, value)}
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}

export default SubComponent;
