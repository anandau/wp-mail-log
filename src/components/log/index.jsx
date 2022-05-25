import React, { useEffect, useState } from "react";
import ReactDOM from "react-dom";
import { fetchLogs } from "./fetch";
import {
  DatePicker,
  Popover,
  Button,
  Toggle,
  ModalPopup,
} from "wpvibes-components";
import DatePickerCustom from '../Shared/DatePicker';
import { FiRefreshCcw } from 'react-icons/fi';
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
import SubComponent from "./SubComponent";
import { getPresets } from '../Shared/DatePicker/utils';
import ReactTable from "../shared/ReactTable";

function Main() {
  let now = new Date();
  const setIntialDates = (date) => {
    let dateSting = new Date(date);
    let conDate = dateSting.toLocaleDateString();
    conDate = conDate.split("/").reverse().join("-");
    return conDate;
  };
  // const initalStartDate = setIntialDates(
  //   new Date(now.setDate(now.getDate() - 30))
  // );
  // const initalEndDate = setIntialDates(new Date());
  const temp = (dateString) => {
    const year = dateString.getFullYear();
    const month = `${dateString.getMonth() + 1}`.padStart(2, "0");
    const day = `${dateString.getDate()}`.padStart(2, "0");
    const stringDate = [year, month, day].join("-");

    return stringDate;
  };
  const initalStartDate = temp(new Date(now.setDate(now.getDate() - 30)));
  const initalEndDate = temp(new Date());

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
  const [date, setDate] = useState(
		dateLabel !== 'Custom'
			? getPresets().filter((p) => p.text === dateLabel)[0]
			: {
					start: moment(startDate),
					end: moment(endDate),
			  }
  );

  console.log('selected rows ', selectedRows);
  const [presets, setPresets] = useState(
		getPresets().map((p) => {
			if (
				p.text === dateLabel &&
				dateLabel !== 'Custom'
			) {
				p.active = true;
			} else {
				p.active = false;
			}
			return p;
		})
	);
  const [preset, setPreset] = useState(dateLabel);
  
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
      startDate: date.start?.format("YYYY-MM-DD"),
      endDate: date.end?.format("YYYY-MM-DD"),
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
          accessor: col,
          Header: getColumnsKey(col)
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
        col = "ID";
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
    //let startDate = new Date(startDateString);
    let startDate = temp(new Date(startDateString));

    //startDate = startDate.split("/").reverse().join("-");
    //let endDate = new Date(endDateString);
    let endDate = temp(new Date(endDateString));

    //endDate = endDate.split("/").reverse().join("-");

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
    setOpen(!isOpen);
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

  const handleRefresh = () => {
    if (pageIndex === 0) getData(0, pageSize);
    setPageIndex(0);
  }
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
    console.log('page index ', pageIndex);
    getData(pageIndex, pageSize);
  }, [pageIndex, pageSize, preset]);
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

  useEffect(() => { }, [showRawHtml, columns]);

  const getChecked = () => {
    return showRawHtml;
  };

  const PopupBodyComponent = () => {
    let popupIcon = "";
    let popupContent = "";
    switch (queryStatus) {
      case "warning":
        // code block
        popupIcon = <AiOutlineWarning />;
        popupContent = "No Row selected. Please select row";
        break;
      case "failed":
        popupIcon = <AiOutlineCloseCircle />;
        popupContent = "Operation Failed. Entries Not Deleted";
        break;
      case "success":
        popupIcon = <AiOutlineCheckCircle />;
        popupContent = "Entries Deleted";
        break;
      case "processing":
        popupIcon = <AiOutlineLoading />;
        popupContent = "Deleteing.....";
        break;
      case "confirm":
        popupIcon = <AiOutlineWarning />;
        if (selectedRows.length > 1) {
          popupContent = `Are you sure you want to delete ${selectedRows.length} entries ?`;
        } else {
          popupContent = `Are you sure you want to delete ${selectedRows.length} entry ?`;
        }
        break;
      // code block
    }
    return (
      <div className={`modal-variant-warning ${queryStatus}`}>
        {popupIcon}
        <span>{popupContent}</span>
      </div>
    );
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

  useEffect(() => { }, [allRowsSelected]);

  const onDateChange = ({ endDate, startDate, preset, closePopup, index }) => {
    setDate({
      start: startDate,
      end: endDate,
    });

    if (preset !== 'Custom') {
      setPresets((prev) => {
        const ps = [...prev].map((p) => ({
          ...p,
          active: false,
        }));
        ps[index].active = true;
        return ps;
      });
    } else {
      setPreset(
        getPresets().map((d) => ({
          ...d,
          active: false,
        }))
      );
    }
    console.log('preset ', preset);
    setPreset(preset);
    closePopup && closePopup(null);
    
  }

  const onRowSelected = (ids) => {
    console.log('ids ', ids);
	};

  return (
    <>
      {/* Contorller Start */}
      {showDeletePopup && (
        <div className="wml-delete-popup popup-overlay">
          <ModalPopup
            afterClose={function noRefCheck() { }}
            footerAlign="right"
            onCancel={() => openPopup()}
            onCloseable={() => openPopup()}
            onConfirm={() => handleDeleteClick()}
            primaryTextBtn="Yes"
            secondaryTextBtn="Cancel"
            variant="simple"
            isFooter={showPopupFooter}
            //warningText={warningText}
            headingText="Delete Entries"
            //isLoading={deleteLoading}
            bodyComponent={<PopupBodyComponent />}
          />
        </div>
      )}
      
      <div className="wml-control-wrapper">
        <div>
          <DatePickerCustom
            presets={presets}
            date={date}
            onChange={onDateChange}
            preset={preset}
          />
        </div>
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
                      label: "This Quarter",
                      startDate: thisQuarter.StartDate,
                      endDate: thisQuarter.EndDate,
                    },
                    {
                      label: "Last Quarter",
                      startDate: lastQuarter.StartDate,
                      endDate: lastQuarter.EndDate,
                    },
                    {
                      label: "This Year",
                      startDate: thisYear.StartDate,
                      endDate: thisYear.EndDate,
                    },
                    {
                      label: "Last Year",
                      startDate: lastYear.StartDate,
                      endDate: lastYear.EndDate,
                    },

                    {
                      label: "Last 30 Days",
                      startDate: new Date(
                        new Date().setDate(new Date().getDate() - 30)
                      ),
                      endDate: new Date(),
                    },
                  ]}
                  variant="tab"
                  startDate={new Date(startDate)}
                  endDate={new Date(endDate)}
                  activeTabIndex={activeTab}
                />
                <div
                  className="buttons-wrap"
                  style={{
                    display: "flex",
                    justifyContent: "center",
                    padding: "5px 0px",
                    justifyContent: "space-around",
                  }}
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
          <div className="wml-action-wrapper">
            <Button
              onClick={() => openPopup()}
              //onClick={() => handleDeleteClick()}
              size="medium"
              variant=""
            >
              <AiFillDelete />
            </Button>
          </div>
        </div>

        <div className="wml-toggle-wrapper">
          <span className="wml-raw-html-toggle">Show Raw HTML</span>
          <Toggle
            onChange={(checked) => setShowRawHtml(!showRawHtml)}
            defaultChecked={false}
          />
          <Button
            onClick={() => handleRefresh()}
            size="medium"
            variant="text"
          >
            <FiRefreshCcw />
          </Button>
        </div>

      </div>
      {/* Contorller End */}
      {/* Table Senction Start */}
      <div className="wml-result-section">
        {!noData ? (
          <div className="wml-table-wrapper">
            <ReactTable
              onRowSelected={onRowSelected}
              data={data}
              columns={columns}
              totalPageCount={5}
              onFetch={getData}
              loading={isLoading}
              resetError={false}
              quickActions={[]}
            />
            {/* <ReactTable
              goToPage={({ gotoPage }) => {
                if (pageIndex === 0) {
                  gotoPage(0);
                }
              }}
              manualPageIndex={pageIndex}
              subComponentPosition="center"
              columns={columns}
              data={data}
              isLoading={isLoading}
              isManualPagination={true}
              controlledPageCount={pages}
              loadingRows={pageSize}
              fetchData={({ pageIndex, pageSize }) => {
                setPageIndex(pageIndex);
                setPageSize(pageSize);
                // getData(pageIndex, pageSize);
              }}
              controlledSubComponent={(row) => (
                <SubComponent
                  rowDetails={row}
                  columns={columns}
                  showRawHtml={showRawHtml}
                  getChecked={getChecked}
                />
              )}
              subComponentDependencies={[showRawHtml]}
              // controlledSubComponent={renderRowSubComponent}
              initialPageIndex={0}
              getCurrentRowDetails={(row) => { }}
              onRowSelected={({ selectedRowIds, selectedRows } = row) => {
                setSelectedRows(selectedRows);
              }}
            /> */}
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
