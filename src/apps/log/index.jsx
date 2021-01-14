import { data } from "autoprefixer";
import React, { useEffect, useState } from "react";
import ReactDOM from "react-dom";
import FetchData from "./Fetchdata";
import DisplayData from "./DisplayData";
import { fetchLogs } from "./fetch";
import Table from "./table/Table";
import { ReactTable, DatePicker, Popover, Button } from "wpvibes-components";
import { AiFillInfoCircle, AiFillWarning } from "react-icons/ai";

function Main() {
  const [noData, setNoData] = useState(false);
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
    data.length <= 0 ? setNoData(true) : setNoData(false);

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
      {/* Contorller Start */}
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
      {/* Contorller End */}

      {/* Table Senction Start */}
      <div className="wml-result-section">
        {!noData ? (
          <div className="wml-table-wrapper">
            <ReactTable
              columns={columns}
              data={data}
              isLoading={data.length <= 0}
              isManualPagination={true}
              controlledPageCount={pages}
              fetchData={({ pageIndex, pageSize }) =>
                getData(pageIndex, pageSize)
              }
              initialPageIndex={0}
            />
          </div>
        ) : (
          <div
            className="wml-no-data-waring-section"
            style={{
              height: "100%",
              width: "100%",
              minHeight: "500px",
              background: "#fff",
              display: "flex",
              flexDirection: "column",
              justifyContent: "center",
              border: "1px solid #ccd0d4",
              borderRadius: "3px",
            }}
          >
            <div
              className="wml-warning-icon"
              style={{
                textAlign: "center",
                color: "#FAAD22",
                fontSize: "50px",
                padding: "10px 0px",
              }}
            >
              {<AiFillWarning />}
            </div>
            <div
              className="wml-warning-title"
              style={{
                textAlign: "center",
                fontSize: "24px",
                padding: "10px 0px",
              }}
            >
              No Data Found
            </div>
            <div
              className="wml-warning-extra"
              style={{ textAlign: "center", padding: "10px 0px" }}
            >
              <a href="#">Read More</a>
            </div>
          </div>
        )}
      </div>

      {/* Table Senction End */}
    </>
  );
}

export default Main;
