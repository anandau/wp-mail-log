import React from "react";
import { AiFillWarning } from "react-icons/ai";
import "./NoData.scss";

const NoData = () => {
  return (
    <div className="wml-no-data-waring-section">
      <div className="wml-warning-icon">{<AiFillWarning />}</div>
      <div className="wml-warning-title">No Data Found</div>
    </div>
  );
};
export default NoData;
