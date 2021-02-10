import React, { useEffect, useState } from "react";
import { Popover, Button, Toggle, DatePicker } from "wpvibes-components";
import { AiFillDelete, AiOutlineReload } from "react-icons/ai";
import { BiRefresh } from "react-icons/bi";

import "./header.scss";

const Header = (props) => {
  const [togglePopover, setTogglePopover] = useState(false);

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

  const handleTogglePopover = () => {
    setTogglePopover(!togglePopover);
  };

  const applyClick = () => {
    setTogglePopover(!togglePopover);
    props.handleApplyClick();
  };

  return (
    <div className="wml-control-wrapper">
      <div className="fv-datePicker-wrapper">
        <Popover
          onVisibilityChange={() => handleTogglePopover()}
          isOpen={togglePopover}
          trigger={["click"]}
          text={"Date Filter"}
          className="wml-date-picker"
          text={props.popoverLabel}
          content={
            <>
              <DatePicker
                onChange={(range, label) => props.setDates(range, label, true)}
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
                startDate={new Date(props.startDate)}
                endDate={new Date(props.endDate)}
                activeTabIndex={props.activeTab}
                rangeColors={["#0071a1"]}
              />
              <div
                className="wml-dp-button-wrap"
                style={{
                  display: "flex",
                  justifyContent: "center",
                  padding: "5px 0px",
                  justifyContent: "space-around",
                }}
              >
                <Button
                  onClick={() => applyClick()}
                  size="medium"
                  variant="primary"
                >
                  Apply
                </Button>
                <Button
                  //onClick={() => handleClick()}
                  size="medium"
                >
                  Cancel
                </Button>
              </div>
            </>
          }
        />
        <div className="wml-action-wrapper">
          <Button onClick={() => props.openPopup()} size="medium" variant="">
            <AiFillDelete />
          </Button>
        </div>
      </div>
      <div className="wml-toggle-wrapper">
        <span className="wml-raw-html-toggle">Show Raw HTML</span>
        <Toggle
          onChange={(checked) => props.messageFormat()}
          defaultChecked={false}
        />
        <div className="wml-reload-wrapper">
          <Button onClick={() => props.refreshData()} size="medium" variant="">
            <BiRefresh />
          </Button>
        </div>
      </div>
    </div>
  );
};

export default Header;
