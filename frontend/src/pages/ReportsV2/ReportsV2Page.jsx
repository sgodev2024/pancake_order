import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Alert, Button, Card, Collapse, DatePicker, Select, Space, Spin, Table, Typography } from 'antd'
import dayjs from 'dayjs'
import api from '../../api/client.js'
import { getApiErrorMessage } from '../../utils/response.js'
import { dateLocale } from '../CareSegments/calendarLocale.js'
import ReportDashboard from './ReportDashboard.jsx'
import { reportLayouts } from './reportLayouts.js'
import { allDetailedReports } from './reportCatalog.js'
import { ReportCatalog, ReportDetail } from './ReportCatalog.jsx'
import './reports-v2.css'

export default function ReportsV2Page() {
  const [layout, setLayout] = useState('ceo')
  const [draft, setDraft] = useState({ from: dayjs().startOf('month').format('YYYY-MM-DD'), to: dayjs().format('YYYY-MM-DD') })
  const [filters, setFilters] = useState(draft)
  const report = useQuery({ queryKey: ['reports-v2', filters], queryFn: async () => (await api.get('/reports-v2', { params: filters })).data, retry: false })
  const data = report.isError ? undefined : report.data
  const detailedReport = allDetailedReports.find(item => item.value === layout)
  const reportOptions = [{ label: 'Dashboard tổng hợp', options: reportLayouts }]
  for (const item of allDetailedReports) {
    let group = reportOptions.find(option => option.label === item.group)
    if (!group) {
      group = { label: item.group, options: [] }
      reportOptions.push(group)
    }
    group.options.push({ value: item.value, label: item.label })
  }
  const exportCsv = () => {
    const rows = [['Ngày','Số đơn','Giao thành công','Doanh thu'], ...(data?.days || []).map(row => [row.label,row.orders,row.delivered,row.revenue])]
    const csv = '\uFEFF' + rows.map(row => row.map(value => `"${String(value).replaceAll('"','""')}"`).join(',')).join('\r\n')
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
    const link = document.createElement('a')
    link.href = url
    link.download = 'bao-cao-v2.csv'
    link.click()
    URL.revokeObjectURL(url)
  }
  return <main className="reports-v2">
    <div className="rv2-heading"><div><Typography.Title level={3}>Báo cáo v2</Typography.Title><Typography.Text type="secondary">Hiệu quả kinh doanh theo cửa hàng, kênh bán và sản phẩm</Typography.Text></div><div className="rv2-report-actions"><Button onClick={() => setLayout('catalog')}>Tất cả báo cáo</Button><div className="rv2-report-picker"><label htmlFor="rv2-layout">Báo cáo</label><Select id="rv2-layout" showSearch optionFilterProp="label" value={layout} onChange={setLayout} options={reportOptions} /></div></div></div>
      <Card><Space wrap align="end"><div><label>Thời gian tạo đơn</label><DatePicker.RangePicker locale={dateLocale} placeholder={['Từ ngày','Đến ngày']} format="DD/MM/YYYY" value={[dayjs(draft.from),dayjs(draft.to)]} allowClear={false} onChange={dates => dates && setDraft({...draft,from:dates[0].format('YYYY-MM-DD'),to:dates[1].format('YYYY-MM-DD')})} /></div><div><label>Cửa hàng</label><Select aria-label="Cửa hàng" allowClear placeholder="Tất cả cửa hàng" style={{width:220}} value={draft.shop_id} onChange={shop_id=>setDraft({...draft,shop_id})} options={(data?.shop_options || []).map(shop=>({value:shop.id,label:shop.name}))} /></div><div><label>Kênh tạo đơn</label><Select aria-label="Kênh tạo đơn" allowClear placeholder="Tất cả kênh" style={{width:180}} value={draft.origin} onChange={origin=>setDraft({...draft,origin})} options={[{value:'pancake',label:'Pancake'},{value:'local_pos',label:'POS'},{value:'huongchat_web',label:'Hương Chất Web'}]} /></div><Button type="primary" loading={report.isFetching} onClick={()=>{setFilters({...draft});if(JSON.stringify(filters)===JSON.stringify(draft)) report.refetch()}}>Lọc báo cáo</Button><Button disabled={!data || report.isFetching || report.isError} onClick={exportCsv}>Xuất CSV theo ngày</Button></Space></Card>
      {report.error && <Alert type="error" showIcon title={getApiErrorMessage(report.error,'Không tải được báo cáo')} />}
      {Number(data?.finance?.missing_prepaid_orders) > 0 && <Alert type="warning" showIcon title={`${data.finance.missing_prepaid_orders} đơn thiếu số tiền trả trước. Tổng giá trị hiện chỉ cộng các khoản tiền đã có trong CRM.`} />}
      <Typography.Paragraph type="secondary">Doanh thu tính từ đơn giao thành công (trạng thái 3, 16), gồm COD và trả trước. Kỳ báo cáo theo ngày tạo đơn. Đơn đã xóa được loại khỏi thống kê.</Typography.Paragraph>
      {layout === 'catalog' && <ReportCatalog onChoose={setLayout} />}
      {layout !== 'catalog' && (report.isPending ? <div className="rv2-loading"><Spin /></div> : data && (detailedReport ? <ReportDetail report={detailedReport} data={data} onChoose={setLayout} /> : <ReportDashboard data={data} layout={layout} onChoose={setLayout} />))}
      {data && <Collapse defaultActiveKey={['missing']} items={[
        {
          key: 'missing',
          label: 'Chưa có dữ liệu nguồn',
          children: <Table size="small" rowKey="report" pagination={false} dataSource={data.missing_sources || []} columns={[
            { title: 'Báo cáo / chỉ số', dataIndex: 'report', width: 240 },
            { title: 'Nguồn còn thiếu', dataIndex: 'reason' },
          ]} />,
        },
        {
          key: 'sources',
          label: 'Nguồn dữ liệu và cách tính',
          children: <ul className="rv2-source-notes">{(data.source_notes || []).map(note => <li key={note}>{note}</li>)}</ul>,
        },
      ]} />}
  </main>
}
