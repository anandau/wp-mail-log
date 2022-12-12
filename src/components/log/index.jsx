import React, { useEffect, useState } from "react";
import { fetchLogs, sendMail } from "./fetch";
import DatePickerCustom from '../Shared/DatePicker';
import { HiRefresh } from '@react-icons/all-files/hi/HiRefresh';
import { HiFilter } from '@react-icons/all-files/hi/HiFilter';
import { HiOutlineFilter } from '@react-icons/all-files/hi/HiOutlineFilter';
import {
  AiFillDelete,
  AiOutlineWarning,
  AiOutlineCloseCircle,
  AiOutlineCheckCircle,
  AiOutlineLoading,
} from "react-icons/ai";
import { BsFillForwardFill } from "react-icons/bs"
import { MdOutlineRefresh } from "react-icons/md"
import "./index.scss";
import moment from 'moment';
import { getPresets } from '../Shared/DatePicker/utils';
import ReactTable from "../shared/ReactTable";
import Modal from "../shared/Modal";
import Button from "../shared/Buttons";
import Toggle from "../shared/Toggle";
import { getFromLocalStorage, setToLocalStorage } from "../shared/utils";
import MailForward from "./MailForward";
import MailResend from "./MailResend";
import SubmissionsFilters from "./SubmissionFilters";

function Main() {
  const localData = getFromLocalStorage("wmlDateFilter");
  const [noData, setNoData] = useState(false);
  const [columns, setColumns] = useState([]);
  const [data, setData] = useState([]);
  const [pages, setPage] = useState([]);
  const [startDate, setStartDate] = useState(
    localData ? moment(localData.startDate) : moment().subtract(29, 'days')
  );
  const [endDate, setEndDate] = useState(
    localData ? moment(localData.endDate) : moment()
  );
  const [isOpen, setOpen] = useState(false);
  const [pageSize, setPageSize] = useState(10);
  const [pageIndex, setPageIndex] = useState(0);
  const [isLoading, setIsLoading] = useState(true);
  //Show Raw HTML or Renderd HMTL In Expanded Section
  const [showRawHtml, setShowRawHtml] = useState(false);
  //Set Selected Rows On Select
  const [selectedRows, setSelectedRows] = useState([]);
  //To Open Model Poup On Delete Click
  const [showDeletePopup, setShowDeletePopup] = useState(false);
  const [showForwardPopup, setShowForwardPopup] = useState(false);
  const [showResendPopup, setShowResendPopup] = useState(false);
  const [sendToMail, setSendToMail] = useState('');
  const [mailContent, setMailContent] = useState(false);
  const [allRowsSelected, setAllRowsSelected] = useState(false);
  const [deleteLoading, setDeleteLoading] = useState(false);
  const [currentPageDataLength, setCurrentPageDataLength] = useState(0);
  const [showPopupFooter, setShowPopupFooter] = useState(true);
  const [queryStatus, setQueryStatus] = useState("");
  const [showFilters, setShowFilters] = useState(false)
  const [dateLabel, setDateLabel] = useState(
    localData ? localData.queryType : 'Last_30_Days'
  );

  const [date, setDate] = useState(
		dateLabel !== 'Custom'
			? getPresets().filter((p) => p.key === dateLabel)[0]
			: {
					start: moment(startDate),
					end: moment(endDate),
			  }
  );

  const [presets, setPresets] = useState(
		getPresets().map((p) => {
			if (
				p.key === dateLabel &&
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
  const [filters, setFilters] = useState([{
    filter: '',
    key: 'contain',
    operator: 'LIKE',
    value: '',
  }]);
  //Get Data For React Table
  const getData = async (pageIndex = 0, pageSize = 10, dates, filter = [], filterRelation = 'OR' ) => {
    setIsLoading(true);
    const params = {
      pageSize: pageSize,
      pageIndex: pageIndex,
      startDate: dates ? dates.start?.format("YYYY-MM-DD") : date.start?.format("YYYY-MM-DD"),
      endDate: dates ? dates.end?.format("YYYY-MM-DD") : date.end?.format("YYYY-MM-DD"),
      filter: filter,
      filterRelation: filterRelation
    };

    const entries = await fetchLogs(params);
    const { columns: cols, data, totalRows } = entries;
    setIsLoading(false);

    if (data.length <= 0) {
      setNoData(true);
      setPageIndex(0);
    } else {
      setNoData(false);
      setPageIndex(pageIndex); 
    }
    setPageSize(pageSize);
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

    // setToLocalStorage('wmlDateFilter', {
		// 	startDate: dates.start || date.start,
		// 	endDate: dates.end || date.end,
		// 	queryType: preset,
		// });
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
    // const localStorageData = JSON.parse(localStorage.getItem("wmlDateFilter"));
    const localStorageData = getFromLocalStorage("wmlDateFilter");
    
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

  // const setDates = (range, label, update) => {
  //   const startDateString = range.selection.startDate;
  //   const endDateString = range.selection.endDate;
  //   //let startDate = new Date(startDateString);
  //   let startDate = temp(new Date(startDateString));

  //   //startDate = startDate.split("/").reverse().join("-");
  //   //let endDate = new Date(endDateString);
  //   let endDate = temp(new Date(endDateString));

  //   //endDate = endDate.split("/").reverse().join("-");

  //   if (update) {
  //     setStartDate(startDate);
  //     setEndDate(endDate);
  //     setDateLabel(label);
  //   }
  // };

  // useEffect(() => {
  //   setDates(
  //     {
  //       selection: {
  //         startDate,
  //         endDate,
  //       },
  //     },
  //     dateLabel,
  //     false
  //   );
  //   setPopoverLabel();
  // }, [startDate, endDate, dateLabel]);

  const handleRefresh = () => {
    if (pageIndex !== 0) {
      setPageIndex(0)
    }
    else {
      getData(0, pageSize);      
    }
  }

  const handleDeleteClick = () => {
    // setDeleteLoading(true);
    setQueryStatus("processing");
    setIsLoading(true);
    // const ids = getSelectedRowIds();
    const ids = selectedRows;

    const { rest_url } = WmlGlobalVar;
    const wml_logs = fetch(`${rest_url}wml/v1/wml_logs/delete`, {
      method: "POST",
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

  // useEffect(() => {
  //   if (!preset || !date) return;
  //   console.log('get data ');
  //   getData(pageIndex, pageSize);
  // }, [preset, date]);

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
      <div className={`wml-flex wml-items-center modal-variant-warning ${queryStatus}`}>
        <span className="wml-pr-3.5 wml-text-4xl">
          {popupIcon}
        </span>
        <span className="wml-text-lg">{popupContent}</span>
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

  const onDateChange = ({ endDate, startDate, preset, closePopup, index }) => {
    setDate({
      start: startDate,
      end: endDate,
    });
    setToLocalStorage('wmlDateFilter', {
			startDate: startDate,
			endDate: endDate,
			queryType: preset,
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
      setPresets(
        getPresets().map((d) => ({
          ...d,
          active: false,
        }))
      );
    }
    setPageIndex(0);
    setPreset(preset);
    closePopup && closePopup(null);
    // getData();
  }
  const onRowSelected = (ids) => {
    setSelectedRows(ids);
  };
  const isOutsideRange = () => false;

  const onForwardClick = () => {
    setShowForwardPopup(!showForwardPopup);
    
    const selectedData = data.filter((p) => p.id === selectedRows[0])
    setMailContent(selectedData[0]);
  }

  const onResendClick = () => {
    setShowResendPopup(!showResendPopup);
    
    const selectedData = data.filter((p) => p.id === selectedRows[0])
    setMailContent(selectedData[0]);
  }

  const applyFilter = (filter, filterRelation) => {
    getData(0, pageSize, date, filter, filterRelation);
  }

  return (
    <>
      {/* Contorller Start */}
      {showDeletePopup && (
        <div className="wml-delete-popup popup-overlay">
          <Modal
            disabledOkButton={selectedRows.length > 0 ? false : true}
            title="Warning"
            description={"Hello"}
            open={showDeletePopup}
            setOpen={setOpen}
            onOkClick={handleDeleteClick}
            okBtnText="Delete"
            modalType="confirm"
            isLoading={deleteLoading}
            loadingDescription="Please wait white your setting are being saved..."
            onCancel={() => { setShowDeletePopup(false) }}
          >
            <PopupBodyComponent />
          </Modal>
        </div>
      )}
      {showForwardPopup && (
            <MailForward data={mailContent} setOpen={setOpen} showForwardPopup={showForwardPopup} onCancel={() => setShowForwardPopup(false)} handleRefresh={handleRefresh} />
        // <div className="wml-delete-popup popup-overlay">
        //   <Modal
        //     disabledOkButton={false}
        //     title="Mail Forward"
        //     description={""}
        //     open={showForwardPopup}
        //     setOpen={setOpen}
        //     onOkClick={handleSendMail}
        //     okBtnText="Forward"
        //     modalType="confirm"
        //     isLoading={deleteLoading}
        //     loadingDescription="Please wait white your setting are being saved..."
        //     onCancel={() => { setShowForwardPopup(false) }}
        //   >
        //     <MailForward data={mailContent}
        //       onInputChange={(value) => setSendToMail(value)} onCancel={() => setShowResendPopup(false)} handleRefresh={handleRefresh} />
        //   </Modal>
        // </div>
      )}
       {showResendPopup && (
        <MailResend setOpen={setOpen} data={mailContent} showResendPopup={showResendPopup} onCancel={() => setShowResendPopup(false)} handleRefresh={handleRefresh} />
      )}
      
      <div className="wml-control-wrapper">
        <div className="wml-flex">
          <div className="wml-datePicker-wrapper">
            <DatePickerCustom
                presets={presets}
                date={date}
                onChange={onDateChange}
                preset={preset}
                isOutsideRange={isOutsideRange}
              />
          </div>
          <div className="wml-action-wrapper">
            <Button
              onClick={() => openPopup()}
              title={selectedRows.length > 0 ? 'Delete entry' : 'Select entry to delete'}
              disabled = { selectedRows.length > 0 ? false : true }
              size="medium"
              variant="primary"
              className="wml-button wml-m-1 wml-py-3 wml-px-2 wml-h-8 wml-border-rounded wml-text-xl"
            >
              <AiFillDelete />
            </Button>
            <Button
              onClick={() => onForwardClick()}
              title={selectedRows.length === 1 ? 'Forward Mail' : 'Select a entry to forward'}
              disabled = { selectedRows.length === 1 ? false : true }
              size="medium"
              variant="primary"
              className="wml-button wml-m-1 wml-py-3 wml-px-2 wml-h-8 wml-border-rounded wml-text-xl"
            >
              <BsFillForwardFill />
            </Button>
            <Button
              onClick={() => onResendClick()}
              title={selectedRows.length === 1 ? 'Resend Mail' : 'Select a entry to resend'}
              disabled = { selectedRows.length === 1 ? false : true }
              size="medium"
              variant="primary"
              className="wml-button  wml-m-1 wml-py-3 wml-px-2 wml-h-8 wml-border-rounded wml-text-xl"
            >
              <MdOutlineRefresh />
            </Button>
            <Button
              onClick={() => setShowFilters(!showFilters)}
              title={"Show Filters"}
              size="medium"
              variant="primary"
              className="wml-button wml-m-1 wml-py-3 wml-px-2 wml-h-8 wml-border-rounded wml-text-xl"
              // disabled={showFilters}
            >
              <HiFilter />
            </Button>
          </div>
        </div>

        <div className="wml-toggle-wrapper wml-flex wml-flex-row wml-items-center">
          <span className="wml-raw-html-toggle wml-pr-2">Show Raw HTML</span>
          <Toggle
            onChange={(checked) => setShowRawHtml(!showRawHtml)}
            defaultEnabled={false}
            className="wml-m-0"
          />
          <Button
            onClick={() => handleRefresh()}
            size="medium"
            variant="text"
            className="wml-flex wml-px-4 wml-py-2 wml-text-base wml-border-0 wml-bg-transparent wml-cursor-pointer"
          >
            <HiRefresh />
          </Button>
        </div>

      </div>
      {showFilters && (
				<SubmissionsFilters
					setShowFilters={setShowFilters}
					// submissionsCount={submissionsCount}
          applyFilter = {applyFilter}
          filters={filters}
          setFilters={setFilters}
				/>
			)}
      {/* Contorller End */}
      {/* Table Senction Start */}
      <div className="wml-result-section">
        {
          <div className="wml-table-wrapper">
            <ReactTable
              onRowSelected={onRowSelected}
              data={data}
              columns={columns}
              totalPageCount={pages}
              onFetch={getData}
              loading={isLoading}
              resetError={false}
              quickActions={[]}
              showRawHtml={showRawHtml}
              date={date}
              pageIndexs={pageIndex}
            />
          </div>
        }
      </div>
      {/* Table Senction End */}
    </>
  );
}

export default Main;
