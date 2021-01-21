import { data } from "autoprefixer";
import React, { useEffect, useState } from "react";
import ReactDOM from "react-dom";
import FetchData from "./Fetchdata";
import DisplayData from "./DisplayData";
import { fetchLogs } from "./fetch";
import Table from "./table/Table";
import { ReactTable, DatePicker, Popover, Button } from "wpvibes-components";
import { AiFillInfoCircle, AiFillWarning } from "react-icons/ai";
import "./index.scss";

function Main() {
  let now = new Date();
  const [noData, setNoData] = useState(false);
  const [columns, setColumns] = useState([]);
  const [data, setData] = useState([]);
  const [pages, setPage] = useState([]);
  const [startDate, setStartDate] = useState(
    new Date(now.setDate(now.getDate() - 30))
  );
  const [endDate, setEndDate] = useState(new Date());
  const [isOpen, setOpen] = useState(false);
  const [pageSize, setPageSize] = useState(5);
  const [pageIndex, setPageIndex] = useState(0);
  const [dfContent, setDfContent] = useState("Date Filter");
  const [dateLabel, setDateLabel] = useState("Last 30 Days");
  const [activeTab, setActiveTab] = useState(0);
  const [isLoading, setIsLoading] = useState(true);
  function getCurrentPreviousQuarter(value) {
    const today = new Date();
    const quarter = Math.floor(today.getMonth() / 3);
    let fistDate;
    let lastDate;

    switch (value) {
      case "previousQuarter":
        fistDate = new Date(today.getFullYear(), quarter * 3 - 3, 1);
        lastDate = new Date(fistDate.getFullYear(), fistDate.getMonth() + 3, 0);
        break;
      case "quarter":
        fistDate = new Date(today.getFullYear(), quarter * 3, 1);
        lastDate = new Date(fistDate.getFullYear(), fistDate.getMonth() + 3, 0);
        break;
      case "previousYear":
        let ly = today.getFullYear() - 1;
        fistDate = new Date(ly, 0, 1, 0, 0, 0);
        lastDate = new Date(ly, 11, 31, 23, 59, 59);
        break;
      case "year":
        let year = today.getFullYear();
        fistDate = new Date(year, 0, 1, 0, 0, 0);
        lastDate = new Date(year, 11, 31, 23, 59, 59);
        break;
    }

    return {
      StartDate: fistDate,
      EndDate: lastDate,
    };
  }

  const lastQuarter = getCurrentPreviousQuarter("previousQuarter");
  const thisQuarter = getCurrentPreviousQuarter("quarter");
  const lastYear = getCurrentPreviousQuarter("previousYear");
  const thisYear = getCurrentPreviousQuarter("year");

  const getData = async (pageIndex = 0, pageSize = 5) => {
    setPageSize(pageSize);
    setPageIndex(pageIndex);

    const dates = getDate();

    console.log({ dates });

    const params = {
      pageSize: pageSize,
      pageIndex: pageIndex,
      startDate: dates.startDate,
      endDate: dates.endDate,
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

  const getDate = () => {
    // console.log({ localStorageData });
    const localStorageData = JSON.parse(localStorage.getItem("dateFilter"));
    if (localStorageData) {
      setStartDate(localStorageData.startDate);
      setEndDate(localStorageData.endDate);
      setDateLabel(localStorageData.label);
      return {
        startDate: localStorageData.startDate,
        endDate: localStorageData.endDate,
      };
    }
    return {
      startDate,
      endDate,
    };
  };

  const setDates = (range, label, update) => {
    const startDateString = range.selection.startDate;
    const endDateString = range.selection.endDate;
    let startDate = new Date(startDateString);
    startDate = startDate.toLocaleDateString();
    startDate = startDate.split("/").reverse().join("-");
    let endDate = new Date(endDateString);
    endDate = endDate.toLocaleDateString();
    endDate = endDate.split("/").reverse().join("-");

    if (update) {
      setStartDate(startDate);
      setEndDate(endDate);
      setDateLabel(label);
    }
  };

  useEffect(() => {
    setDates(
      {
        selection: {
          startDate,
          endDate,
        },
      },
      dateLabel,
      false
    );
    setPopoverLabel();
  }, [startDate, endDate, dateLabel]);

  // useEffect(() => {
  //   setDateLabel(), dateLabel;
  // });

  const handleClick = () => {
    setOpen(!isOpen);
    setPopoverLabel();
  };

  const handleApplyClick = () => {
    setOpen(!isOpen);
    const dateFilter = {
      startDate: startDate,
      endDate: endDate,
      label: dateLabel,
    };
    localStorage.setItem("dateFilter", JSON.stringify(dateFilter));

    getData(pageIndex, pageSize);
    setPopoverLabel();
  };

  const setPopoverLabel = () => {
    if (endDate === startDate) {
      setDfContent(`${dateLabel} (${startDate})`);
    } else {
      setDfContent(`${dateLabel} (${startDate} To ${endDate})`);
    }
  };

  //useEffect(() => {}, [columns]);
  useEffect(() => {}, []);
  console.log("StartDate", startDate);
  console.log("EndDate", endDate);
  console.log("label", dateLabel);
  return (
    <>
      {/* Contorller Start */}
      <div className="wml-control-wrapper">
        <div className="fv-datePicker-wrapper">
          <Popover
            onVisibilityChange={() => handleClick()}
            isOpen={isOpen}
            trigger={["click"]}
            text={dfContent}
            content={
              <>
                <DatePicker
                  onChange={(range, label) => setDates(range, label, true)}
                  customRange={[
                    {
                      label: "Last 30 Days",
                      startDate: new Date(
                        new Date().setDate(new Date().getDate() - 30)
                      ),
                      endDate: new Date(),
                    },
                    {
                      label: "Last Quarter",
                      startDate: lastQuarter.StartDate,
                      endDate: lastQuarter.EndDate,
                    },
                    {
                      label: "This Quarter",
                      startDate: thisQuarter.StartDate,
                      endDate: thisQuarter.EndDate,
                    },
                    {
                      label: "Last Year",
                      startDate: lastYear.StartDate,
                      endDate: lastYear.EndDate,
                    },
                    {
                      label: "This Year",
                      startDate: thisYear.StartDate,
                      endDate: thisYear.EndDate,
                    },
                  ]}
                  variant="tab"
                  startDate={new Date(startDate)}
                  endDate={new Date(endDate)}
                  activeTabIndex={activeTab}
                />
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
              // customRange={[
              //   {
              //     label: " Custom Todat",
              //     startDate: new Date(),
              //     endDate: new Date(),
              //   },
              // ]}
              customRange={[
                {
                  label: "Last 30 Days",
                  startDate: new Date(now.getDate() - 30),
                  endDate: new Date(),
                },
              ]}
              getCurrentRowDetails={(rowDetail) => {
                console.log({ rowDetail });
              }}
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
