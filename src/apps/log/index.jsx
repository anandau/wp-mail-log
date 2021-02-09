import React, { useEffect, useState } from "react";
import ReactDOM from "react-dom";
import { fetchLogs } from "./fetch";
import {
  ReactTable,
  DatePicker,
  Popover,
  Button,
  Toggle,
  ModalPopup,
} from "wpvibes-components";
import {
  AiFillInfoCircle,
  AiFillWarning,
  AiFillDelete,
  AiOutlineWarning,
  AiOutlineCloseCircle,
  AiOutlineCheckCircle,
  AiOutlineLoading,
} from "react-icons/ai";
import "./index.scss";
import SubComponent from "../../components/SubComponent";
import Header from "../../components/Header";
import Popup from "../../components/Popup";
import Table from "../../components/Table";

function Main() {
  let now = new Date();
  const setIntialDates = (date) => {
    let dateSting = new Date(date);
    let conDate = dateSting.toLocaleDateString();
    conDate = conDate.split("/").reverse().join("-");
    return conDate;
  };
  const initalStartDate = setIntialDates(
    new Date(now.setDate(now.getDate() - 30))
  );
  const initalEndDate = setIntialDates(new Date());

  const [noData, setNoData] = useState(false);
  const [columns, setColumns] = useState([]);
  const [data, setData] = useState([]);
  const [pages, setPage] = useState([]);
  const [startDate, setStartDate] = useState(initalStartDate);
  const [endDate, setEndDate] = useState(initalEndDate);
  const [isOpen, setOpen] = useState(false);
  const [pageSize, setPageSize] = useState(5);
  const [pageIndex, setPageIndex] = useState(0);
  const [dfContent, setDfContent] = useState("Date Filter");
  const [dateLabel, setDateLabel] = useState("Last 30 Days");
  const [activeTab, setActiveTab] = useState(0);
  const [isLoading, setIsLoading] = useState(true);
  const [rowDetails, setRowDetails] = useState([]);
  const [subComponent, setSubComponent] = useState(null);
  //Show Raw HTML or Renderd HMTL In Expanded Section
  const [showRawHtml, setShowRawHtml] = useState(false);
  //Set Selected Rows On Select
  const [selectedRows, setSelectedRows] = useState([]);
  //To Open Model Poup On Delete Click
  const [showDeletePopup, setShowDeletePopup] = useState(false);
  const [allRowsSelected, setAllRowsSelected] = useState(false);
  const [deleteLoading, setDeleteLoading] = useState(false);
  const [currentPageDataLength, setCurrentPageDataLength] = useState(0);
  const [showPopupFooter, setShowPopupFooter] = useState(true);
  const [queryStatus, setQueryStatus] = useState("");

  //Preset Values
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

  //Get Data For React Table
  const getData = async (pageIndex = 0, pageSize = 5) => {
    setIsLoading(true);

    const dates = getDate();

    const params = {
      pageSize: pageSize,
      pageIndex: pageIndex,
      startDate: dates.startDate,
      endDate: dates.endDate,
    };

    const entries = await fetchLogs(params);
    const { columns: cols, data, totalRows } = entries;
    setIsLoading(false);

    if (data.length <= 0) {
      setNoData(true);
      // setPageIndex(0);
    } else {
      setNoData(false);
    }

    data.length && setCurrentPageDataLength(data.length);

    setColumns(
      cols.map((col) => {
        return {
          key: col,
          label: getColumnsKey(col)
            .replace(/^./, (str) => str.toUpperCase())
            .replace(/_{1,}/g, " "),
        };
      })
    );

    setData(data);

    setPage(Math.ceil(totalRows / pageSize));

    // setPageSize(pageSize);
    // setPageIndex(pageIndex);
  };

  //Set Column Keys
  const getColumnsKey = (col) => {
    switch (col) {
      case "to_email":
        // code block
        col = "to";
        break;
      case "id":
        col = "#";
        break;
      default:
        col = col;
      // code block
    }
    return col;
  };

  //Get Date From Date Picker
  const getDate = () => {
    const localStorageData = JSON.parse(localStorage.getItem("dateFilter"));
    if (localStorageData) {
      setStartDate(localStorageData.startDate);
      setEndDate(localStorageData.endDate);
      setDateLabel(localStorageData.label);
      return {
        startDate: localStorageData.startDate,
        endDate: localStorageData.endDate,
        isLocalStorage: true,
      };
    } else {
      return {
        startDate,
        endDate,
        isLocalStorage: false,
      };
    }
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
    const { startDate, endDate, isLocalStorage } = getDate();
    if (isLocalStorage) {
      setStartDate(startDate);
      setEndDate(endDate);
    } else {
      setStartDate(initalStartDate);
      setEndDate(initalEndDate);
      setDateLabel("Last 30 Days");
    }
    // setPopoverLabel();
    setOpen(!isOpen);
  };

  const handleApplyClick = () => {
    noData && setNoData(false);
    setIsLoading(true);
    const dateFilter = {
      startDate: startDate,
      endDate: endDate,
      label: dateLabel,
    };
    localStorage.setItem("dateFilter", JSON.stringify(dateFilter));

    if (pageIndex === 0) getData(0, pageSize);
    setPageIndex(0);
    setPopoverLabel();
  };

  const setPopoverLabel = () => {
    "Custom" === dateLabel ? setActiveTab(1) : setActiveTab(0);
    if (endDate === startDate) {
      setDfContent(`${dateLabel} (${startDate})`);
    } else {
      setDfContent(`${dateLabel} (${startDate} To ${endDate})`);
    }
  };
  const getSelectedRowIds = () => {
    let selectedIds = [];
    selectedRows.forEach((row, index) => {
      selectedIds.push(row.original.id);
    });
    return selectedIds;
  };

  const handleDeleteClick = () => {
    // setDeleteLoading(true);
    setQueryStatus("processing");
    setIsLoading(true);
    const ids = getSelectedRowIds();

    const { rest_url } = WmlGlobalVar;
    const wml_logs = fetch(`${rest_url}wml/v1/wml_logs`, {
      method: "DELETE",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-WP-Nonce": WmlGlobalVar.nonce,
      },
      body: JSON.stringify(ids),
    })
      .then((res) => res.json())
      .then((data) => {
        // setDeleteLoading(false);
        const { status, message } = data;
        if (status === "passed") {
          setQueryStatus("success");
          setShowPopupFooter(false);
          if (allRowsSelected) {
            let newPage = pageIndex - 1;
            setTimeout(() => {
              setShowDeletePopup(false);
              setPageIndex(newPage);
              setAllRowsSelected(false);
              // getData(newPage, pageSize);
            }, 1000);
          } else {
            setTimeout(() => {
              setShowDeletePopup(false);
              getData(pageIndex, pageSize);
            }, 1000);
          }
        } else {
          setQueryStatus("failed");
          setShowPopupFooter(false);
          setTimeout(() => {
            setShowDeletePopup(false);
            getData(pageIndex, pageSize);
          }, 2000);
        }
      });
    return wml_logs;
  };

  useEffect(() => {
    getData(pageIndex, pageSize);
  }, [pageIndex, pageSize]);
  // useEffect(() => {}, []);

  const createSubComponent = (rowDetail) => {
    const rowData = rowDetail.row.original;
    const subComponentCols = Object.keys(rowData);
    const subComponentColumns = subComponentCols.map((col) => {
      return col
        .replace(/^./, (str) => str.toUpperCase())
        .replace(/_{1,}/g, " ");
    });
    const subComponentValues = Object.values(rowData);
  };

  const renderRowSubComponent = React.useCallback(
    (row) => {
      return (
        <SubComponent
          rowDetails={row}
          columns={columns}
          showRawHtml={showRawHtml}
        />
      );
    },
    [showRawHtml, data]
  );

  useEffect(() => {}, [showRawHtml, columns]);

  const getChecked = () => {
    return showRawHtml;
  };

  const openPopup = () => {
    if (selectedRows.length == currentPageDataLength) {
      setAllRowsSelected(true);
    }

    if (selectedRows.length == 0) {
      setQueryStatus("warning");
      setShowPopupFooter(false);
      setShowDeletePopup(!showDeletePopup);
      //setShowNoRowSelectedPopup(!showNoRowSelectedPopup);
    } else {
      setQueryStatus("confirm");
      setShowPopupFooter(true);
      setShowDeletePopup(!showDeletePopup);
    }
  };

  const setMessageFormat = () => {
    setShowRawHtml(!showRawHtml);
  };

  const setInitialFetchData = (pI, pS) => {
    setPageIndex(pI);
    setPageSize(pS);
  };
  const addSelectedRow = (selectRows) => {
    setSelectedRows(selectRows);
  };

  const tableSettingData = {
    pageIndex: pageIndex,
    pageSize: pageSize,
    columns: columns,
    data: data,
    isLoading: isLoading,
    controlledPageCount: pages,
    setInitialFetchData: setInitialFetchData,
    addSelectedRow: addSelectedRow,
    showRawHtml: showRawHtml,
    getChecked: getChecked,
    renderRowSubComponent: renderRowSubComponent,
  };

  console.log({ tableSettingData });
  useEffect(() => {}, [allRowsSelected]);
  return (
    <>
      {/* Contorller Start */}
      {showDeletePopup && (
        <>
          <Popup
            openPopup={openPopup}
            showFooter={showPopupFooter}
            queryStatus={queryStatus}
            selectedRows={selectedRows}
            handleDeleteClick={handleDeleteClick}
          />
        </>
      )}
      <Header
        openPopup={openPopup}
        messageFormat={setMessageFormat}
        startDate={startDate}
        endDate={endDate}
        popoverLabel={dfContent}
        setDates={setDates}
        handleApplyClick={handleApplyClick}
      />

      {/* Contorller End */}
      {/* Table Senction Start */}
      <div className="wml-result-section">
        {!noData ? (
          <div className="wml-table-wrapper">
            <Table
              tableSettingData={tableSettingData}
              setInitialFetchData={setInitialFetchData}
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
            ></div>
          </div>
        )}
      </div>
      {/* Table Senction End */}
    </>
  );
}

export default Main;
