import { useState } from 'react'
import { Alert, Button, Collapse, Empty, Input, Space, Table, Tag, Typography } from 'antd'
import { allDetailedReports, missingReportSource, tableSource } from './reportCatalog.js'
import { reportLayouts } from './reportLayouts.js'
import ReportDashboard from './ReportDashboard.jsx'

export function ReportCatalog({ onChoose }) {
  const [search, setSearch] = useState('')
  const matches = report => report.label.toLocaleLowerCase('vi').includes(search.trim().toLocaleLowerCase('vi'))
  const groups = [{ label: 'Dashboard tổng hợp', reports: reportLayouts.filter(report => report.value !== 'catalog') }]
  for (const report of allDetailedReports) {
    let group = groups.find(item => item.label === report.group)
    if (!group) {
      group = { label: report.group, reports: [] }
      groups.push(group)
    }
    group.reports.push(report)
  }
  const sections = groups.map(group => ({ ...group, reports: group.reports.filter(matches) })).filter(group => group.reports.length)
  return <section className="rv2-full-catalog">
    <Input.Search aria-label="Tìm báo cáo" allowClear placeholder="Tìm theo tên báo cáo…" value={search} onChange={event => setSearch(event.target.value)} style={{ maxWidth: 420 }} />
    <Typography.Paragraph type="secondary">36 báo cáo dạng bảng · 53 thẻ báo cáo · 9 dashboard tổng hợp</Typography.Paragraph>
    {sections.length ? <Collapse key={search ? 'search' : 'all'} defaultActiveKey={sections.map(group => group.label)} items={sections.map(group => ({
      key: group.label,
      label: <Space>{group.label}<Tag>{group.reports.length}</Tag></Space>,
      children: <div className="rv2-catalog">{group.reports.map(report => <button key={report.value} onClick={() => onChoose(report.value)}><strong>{report.label}</strong><span>Mở báo cáo →</span></button>)}</div>,
    }))} /> : <Empty description="Không tìm thấy báo cáo" />}
  </section>
}

const formatValue = (value, column, field) => {
  if (value === null || value === undefined || (typeof value === 'number' && !Number.isFinite(value))) {
    return <span className="rv2-missing-cell">Chưa có dữ liệu nguồn</span>
  }
  if (field === 'segment') return value === 'returning' ? 'Quay lại' : 'Mua mới trong kỳ'
  if (field === 'label') return value
  const numeric = Number(value)
  if (/tỷ lệ|tl |%/i.test(column)) return numeric.toLocaleString('vi-VN', { maximumFractionDigits: 2 }) + '%'
  if (/doanh|giá trị|tiền|thu|chiết|phí|vat/i.test(column)) return numeric.toLocaleString('vi-VN', { maximumFractionDigits: 0 }) + ' ₫'
  return numeric.toLocaleString('vi-VN')
}

export function ReportDetail({ report, data, onChoose }) {
  if (report.id === 'report-tong-the-cua-hang') {
    return <section className="rv2-detail"><Space><Button onClick={() => onChoose('catalog')}>Danh mục báo cáo</Button><Typography.Title level={4}>{report.label}</Typography.Title></Space><ReportDashboard layout="detail" data={data} onChoose={onChoose} panels={['shops','overview','appointment','costs']} /><Alert type="info" title="Chưa có dữ liệu nguồn" description="Chưa có giá vốn, sổ nhập xuất và chiết khấu tổng hợp để đối soát toàn chuỗi." /></section>
  }
  if (report.kind === 'widget') {
    return <section className="rv2-detail">
      <Space wrap><Button onClick={() => onChoose('catalog')}>Danh mục báo cáo</Button><Typography.Title level={4}>{report.label}</Typography.Title></Space>
      {report.note && report.panels.length > 0 && <Alert showIcon type="info" title="Phạm vi dữ liệu hiện có" description={report.note} />}
      {report.panels.length ? <ReportDashboard layout="detail" data={data} onChoose={onChoose} panels={report.panels} /> : <Alert showIcon type="info" title="Chưa có dữ liệu nguồn" description={missingReportSource(report)} />}
    </section>
  }
  const source = tableSource(report, data)
  const fields = source.fields
  const missing = report.columns.filter(column => column !== 'STT' && !fields[column])
  const connected = report.columns.filter(column => column !== 'STT' && fields[column])
  const columns = report.columns.map((column, index) => ({
    title: column,
    key: String(index),
    width: column === 'STT' ? 70 : 200,
    render: (_, row, rowIndex) => column === 'STT' ? rowIndex + 1 : formatValue(row[fields[column]], column, fields[column]),
  }))
  if (report.id === 'daily') columns.unshift({ title: 'Ngày tạo đơn (CRM)', dataIndex: 'label', key: 'created-date', width: 180 })
  return <section className="rv2-detail">
    <Space wrap><Button onClick={() => onChoose('catalog')}>Danh mục báo cáo</Button><Typography.Title level={4}>{report.label}</Typography.Title></Space>
    <Alert showIcon type={connected.length ? 'info' : 'warning'} title={connected.length ? 'Nguồn dữ liệu CRM' : 'Chưa có dữ liệu nguồn'} description={source.note} />
    {missing.length > 0 && <Alert type="warning" title="Chưa có dữ liệu nguồn cho các cột" description={missing.join(' · ')} />}
    {report.metrics.length > 0 && <Space wrap>{report.metrics.map(metric => <Tag key={metric}>{metric}</Tag>)}</Space>}
    {columns.length ? <Table size="small" rowKey="reportRowKey" columns={columns} dataSource={source.rows.map((row, index) => ({ ...row, reportRowKey: String(index) }))} pagination={false} scroll={{ x: columns.length * 200 }} locale={{ emptyText: connected.length ? 'Chưa có bản ghi trong kỳ lọc' : 'Chưa có dữ liệu nguồn' }} /> : <Alert type="info" title="Chưa có dữ liệu nguồn" description="Các chỉ số tổng hợp của mẫu này cần bổ sung nguồn và quy tắc tính trước khi có số liệu." />}
  </section>
}
