import React from "react";
import { ModalPopup } from "wpvibes-components";
import {
  AiFillInfoCircle,
  AiFillWarning,
  AiFillDelete,
  AiOutlineWarning,
  AiOutlineCloseCircle,
  AiOutlineCheckCircle,
  AiOutlineLoading,
} from "react-icons/ai";

const Popup = (props) => {
  const PopupBodyComponent = (props) => {
    let { queryStatus } = props;
    console.log("PopubBody Component Called");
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
        if (props.selectedRows.length > 1) {
          popupContent = `Are you sure you want to delete ${props.selectedRows.length} entries ?`;
        } else {
          popupContent = `Are you sure you want to delete ${props.selectedRows.length} entry ?`;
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

  return (
    <div className="wml-delete-popup popup-overlay">
      <ModalPopup
        footerAlign="right"
        onCancel={() => props.openPopup()}
        onCloseable={() => props.openPopup()}
        onConfirm={() => props.handleDeleteClick()}
        primaryTextBtn="Yes"
        secondaryTextBtn="Cancel"
        variant="simple"
        isFooter={props.showFooter}
        //warningText={warningText}
        headingText="Delete Entries"
        //isLoading={deleteLoading}
        bodyComponent={
          <PopupBodyComponent
            queryStatus={props.queryStatus}
            selectedRows={props.selectedRows}
          />
        }
      />
    </div>
  );
};
export default Popup;
