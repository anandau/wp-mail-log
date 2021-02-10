import React, { useEffect } from "react";
import "./table.scss";
import { ReactTable } from "wpvibes-components";
import SubComponent from "./SubComponent";
const Table = (props) => {
  useEffect(() => {}, [props]);
  console.log(props.tableSettingData);
  return (
    <>
      <ReactTable
        goToPage={({ gotoPage }) => {
          if (props.tableSettingData.pageIndex === 0) {
            gotoPage(0);
          }
          if (props.tableSettingData.isRefresh) {
            gotoPage(0);
            props.tableSettingData.refreshData();
          }
        }}
        manualPageIndex={props.tableSettingData.pageIndex}
        subComponentPosition="center"
        columns={props.tableSettingData.columns}
        data={props.tableSettingData.data}
        isLoading={props.tableSettingData.isLoading}
        isManualPagination={true}
        controlledPageCount={props.tableSettingData.controlledPageCount}
        fetchData={({ pageIndex, pageSize }) =>
          props.tableSettingData.setInitialFetchData(pageIndex, pageSize)
        }
        controlledSubComponent={(row) => (
          <SubComponent
            rowDetails={row}
            columns={props.tableSettingData.columns}
            getChecked={props.tableSettingData.getChecked}
            showRawHtml={props.tableSettingData.showRawHtml}
          />
        )}
        subComponentDependencies={[props.tableSettingData.showRawHtml]}
        controlledSubComponent={props.tableSettingData.renderRowSubComponent}
        initialPageIndex={0}
        getCurrentRowDetails={(row) => {}}
        onRowSelected={({ selectedRowIds, selectedRows } = row) =>
          props.tableSettingData.addSelectedRow(selectedRows)
        }
      />
    </>
  );
};
export default Table;
