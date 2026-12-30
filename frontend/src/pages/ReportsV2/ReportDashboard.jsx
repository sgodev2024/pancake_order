import { getOrderStatus } from '../../constants/order.js'
import { reportLayouts } from './reportLayouts.js'
import { Empty, Table } from 'antd'


const colors = ['#20a7ef', '#10b89c', '#ffbe24', '#f35c72', '#a37bdb', '#54cbd5']
const money = value => Number(value || 0).toLocaleString('vi-VN') + ' ₫'
const number = value => Number(value || 0).toLocaleString('vi-VN')

function Panel({ name, title, children, banner }) {
  return <section className={`rv2-panel rv2-${name}${banner ? ' rv2-banner' : ''}`}>
    <h2>{title}</h2>
    {children}
  </section>
}

function Missing({ children }) {
  return <div className="rv2-missing"><span>Chưa có dữ liệu nguồn</span><small>{children}</small></div>
}

function Distribution({ rows = [], field = 'revenue', currency = true, donut = false, maxItems = 6 }) {
  const positiveRows = rows.filter(row => Number(row[field]) > 0)
  if (!positiveRows.length) return <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có dữ liệu trong kỳ" />
  const total = positiveRows.reduce((sum, row) => sum + Number(row[field]), 0)
  const visible = positiveRows.slice(0, maxItems)
  const remainder = positiveRows.slice(maxItems).reduce((sum, row) => sum + Number(row[field]), 0)
  const chartRows = remainder ? [...visible, { label: 'Khác', [field]: remainder }] : visible
  const gradient = chartRows.reduce((result, row, index) => {
    const end = result.offset + Number(row[field]) / total * 100
    return {
      offset: end,
      stops: [...result.stops, colors[index % colors.length] + ' ' + result.offset + '% ' + end + '%'],
    }
  }, { offset: 0, stops: [] }).stops.join(',')
  const max = Math.max(...chartRows.map(row => Number(row[field])))
  return <div className={donut ? 'rv2-distribution' : 'rv2-distribution rv2-horizontal'}>
    {donut && <div role="img" aria-label={chartRows.map(row => `${row.label} ${number(row[field])}`).join(', ')} className="rv2-donut" style={{ background: `conic-gradient(${gradient})` }}><span>{currency ? money(total) : number(total)}</span></div>}
    <div className="rv2-legend">{chartRows.map((row, index) => <div key={index}>
      <span className="rv2-key" style={{ background: colors[index % colors.length] }} />
      <span title={String(row.label)}>{row.label}</span>
      <strong>{currency ? money(row[field]) : number(row[field])}</strong>
      {!donut && <div className="rv2-track"><i style={{ width: `${Number(row[field]) / max * 100}%`, background: colors[index % colors.length] }} /></div>}
    </div>)}</div>
  </div>
}

function DailyChart({ rows = [], field = 'revenue', currency = true }) {
  if (!rows.length) return <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Chưa có dữ liệu trong kỳ" />
  const max = Math.max(1, ...rows.map(row => Number(row[field])))
  return <div className="rv2-daily" role="img" aria-label={rows.map(row => `${row.label} ${number(row[field])}`).join(', ')}>
    {rows.map(row => <div key={row.label} title={`${row.label} · ${currency ? money(row[field]) : number(row[field])}`}>
      <i style={{ height: `${Number(row[field]) / max * 100}%` }} />
      <small>{row.label.slice(5)}</small>
    </div>)}
  </div>
}

const reportColumns = [
  { title: 'Nhóm', dataIndex: 'label' },
  { title: 'Số đơn', dataIndex: 'orders', render: number },
  { title: 'Giao thành công', dataIndex: 'delivered', render: number },
  { title: 'Doanh thu', dataIndex: 'revenue', render: money },
]

function SummaryTable({ rows = [], customer = false }) {
  return <Table size="small" rowKey={row => row.label} columns={customer ? [{ ...reportColumns[0], title: 'Khách hàng' }, ...reportColumns.slice(1)] : reportColumns} dataSource={rows} pagination={{ pageSize: 5 }} scroll={{ x: 490 }} />
}

export default function ReportDashboard({ data, layout, onChoose, panels }) {
  const metrics = data.metrics || {}
  const buyers = data.buyer_metrics || {}
  const care = data.care || {}
  const careStatus = [
    { label: 'Đã chăm sóc', count: care.completed_by_schedule || 0 },
    { label: 'Quá hạn chưa chăm sóc', count: care.overdue || 0 },
    { label: 'Đang chờ chăm sóc', count: care.pending || 0 },
    { label: 'Trạng thái khác', count: care.other || 0 },
  ]
  const average = Number(metrics.delivered) ? Number(metrics.revenue) / Number(metrics.delivered) : 0
  const channels = (data.channels || []).map(row => ({ ...row, label: ({ local_pos: 'POS', pancake: 'Pancake', huongchat_web: 'Hương Chất Web' })[row.label] || row.label }))
  const statuses = (data.statuses || []).map(row => ({ ...row, label: getOrderStatus(row.label).label }))
  const productTable = <Table size="small" rowKey="label" columns={[{ title: 'Sản phẩm', dataIndex: 'label' }, { title: 'Số lượng', dataIndex: 'quantity', render: number }, { title: 'Số đơn', dataIndex: 'orders', render: number }]} dataSource={data.products || []} pagination={{ pageSize: 5 }} />
  const kpis = <div className="rv2-kpis">{[
    ['Tổng số đơn', number(metrics.orders)], ['Giao thành công', number(metrics.delivered)],
    ['Doanh thu', money(metrics.revenue)], ['Giá trị đơn giao TB', money(average)],
    ['Tổng giá trị đơn', money(metrics.sales)], ['Tỷ lệ giao thành công', (Number(metrics.orders) ? Number(metrics.delivered) / Number(metrics.orders) * 100 : 0).toFixed(1) + '%'],
  ].map(([label, value], index) => <div key={label}><h3>{label}</h3><strong style={{ color: colors[index % colors.length] }}>{value}</strong></div>)}</div>
  const cards = {
    activity: <Panel name="activity" title="Báo cáo hoạt động"><p>{number(metrics.orders)} đơn hàng · {number(metrics.delivered)} giao thành công</p><Distribution rows={channels} field="orders" currency={false} /></Panel>,
    staff: <Panel name="staff" title="Doanh thu theo người tạo đơn"><Distribution rows={data.staff} /><small>Ghi nhận theo người tạo đơn; {number(data.staff_unlinked_orders)} đơn chưa liên kết nhân viên.</small></Panel>,
    new: <Panel name="new" title="Khách mua mới / quay lại"><Distribution rows={data.buyer_segments} field="count" currency={false} donut /><small>{number(buyers.unlinked_delivered_orders)} đơn giao thành công chưa liên kết được hồ sơ.</small></Panel>,
    orders: <Panel name="orders" title="Đơn hàng theo ngày"><DailyChart rows={data.days} field="orders" currency={false} /></Panel>,
    funnel: <Panel name="funnel" title="Chuyển đổi khách hàng"><Missing>Cần liên kết cơ hội, tác nghiệp và đơn hàng.</Missing></Panel>,
    status: <Panel name="status" title="Trạng thái đơn hàng"><Distribution rows={statuses} field="orders" currency={false} donut maxItems={statuses.length} /></Panel>,
    statusRevenue: <Panel name="statusRevenue" title="Doanh thu theo trạng thái"><Distribution rows={statuses} donut maxItems={statuses.length} /><small>Doanh thu chỉ tính trạng thái Đã nhận và Đã thu tiền.</small></Panel>,
    interactions: <Panel name="interactions" title="Lượt chăm sóc hoàn tất theo ngày"><DailyChart rows={care.interaction_days} field="count" currency={false} /><small>Theo time_care và trạng thái đã chăm sóc.</small></Panel>,
    sales: <Panel name="sales" title="Doanh thu theo ngày"><DailyChart rows={data.days} /></Panel>,
    source: <Panel name="source" title="Doanh thu theo nguồn"><Distribution rows={data.sources} donut /></Panel>,
    transactions: <Panel name="transactions" title="Tỷ trọng giao dịch"><Distribution rows={channels} field="orders" currency={false} donut /></Panel>,
    overview: <Panel name="overview" title="Báo cáo tổng quan">{kpis}</Panel>,
    finance: <Panel name="finance" title="TÀI CHÍNH" banner><span>Doanh thu giao thành công</span><strong>{money(metrics.revenue)}</strong><span>{number(metrics.delivered)} đơn hàng · Tiền nhận đã ghi trên đơn {money(data.finance?.recorded_cash)}</span></Panel>,
    customer: <Panel name="customer" title="KHÁCH MUA THÀNH CÔNG" banner><strong>{number(buyers.total)}</strong><span>Mua mới {number(buyers.new)} · Quay lại {number(buyers.returning)}</span></Panel>,
    appointment: <Panel name="appointment" title="LỊCH CHĂM SÓC" banner><strong>{number(care.scheduled)}</strong><span>Đã chăm sóc {number(care.completed_by_schedule)} · Quá hạn {number(care.overdue)}</span></Panel>,
    employees: <Panel name="employees" title="Lượt hoàn tất theo nhân viên CSKH"><Distribution rows={care.staff} field="count" currency={false} /><small>Người được phân công trên lịch đã hoàn tất trong kỳ.</small></Panel>,
    occupancy: <Panel name="occupancy" title="Báo cáo lấp đầy"><Missing>Cần dữ liệu chỗ đặt và công suất phục vụ.</Missing></Panel>,
    booking: <Panel name="booking" title="Lịch CSKH theo ngày"><DailyChart rows={care.days} field="count" currency={false} /><small>Kỳ báo cáo theo ngày hẹn chăm sóc.</small></Panel>,
    bookingHours: <Panel name="bookingHours" title="Khung giờ đặt lịch"><Missing>Ngày hẹn CSKH hiện chưa ghi nhận giờ đặt lịch dịch vụ.</Missing></Panel>,
    products: <Panel name="products" title="Sản phẩm đã giao"><Distribution rows={data.products} field="quantity" currency={false} donut /></Panel>,
    services: <Panel name="services" title="Báo cáo dịch vụ"><Missing>Cần phân loại sản phẩm và dịch vụ.</Missing></Panel>,
    shops: <Panel name="shops" title="Doanh thu cửa hàng"><Distribution rows={data.shops} /></Panel>,
    pos: <Panel name="pos" title="Đơn POS theo cửa hàng"><SummaryTable rows={data.pos_shops} /></Panel>,
    customers: <Panel name="customers" title="Khách hàng mua trong kỳ"><SummaryTable rows={data.customers} customer /></Panel>,
    productTable: <Panel name="productTable" title="Sản phẩm trong đơn giao thành công">{productTable}</Panel>,
    address: <Panel name="address" title="Đơn hàng theo tỉnh/thành"><Distribution rows={data.regions} field="orders" currency={false} donut /><small>Theo province_id trên đơn hàng.</small></Panel>,
    gender: <Panel name="gender" title="Giới tính"><Missing>Cần dữ liệu giới tính được xác nhận.</Missing></Panel>,
    groups: <Panel name="groups" title="Hạng thành viên của khách mua"><Distribution rows={data.customer_tiers} field="count" currency={false} donut /><small>Hạng hiện tại của khách mua thành công trong kỳ.</small></Panel>,
    careStatus: <Panel name="careStatus" title="Trạng thái lịch chăm sóc"><Distribution rows={careStatus} field="count" currency={false} donut /></Panel>,
    costs: <Panel name="costs" title="Giá vốn và lợi nhuận"><Missing>Cần nguồn giá vốn, chi phí và phí sàn.</Missing></Panel>,
  }
  const arrangements = {
    business: ['activity','staff','new','orders','funnel','status','interactions','sales','source','transactions'],
    ceo: ['activity','staff','new','orders','funnel','status','interactions','sales','source','transactions'],
    overview: ['overview','sales','source','shops','status','customer','appointment','careStatus'],
    online: ['staff','employees','sales','funnel','transactions','overview','source'],
    offline: ['finance','customer','appointment','employees','occupancy','booking','products','services','pos','careStatus'],
    customers: ['customer','customers','address','gender','groups'],
    'ceo-customers': ['customer','products','address','gender','groups','customers'],
    products: ['finance','products','services','productTable','costs'],
    finance: ['finance','sales','shops','costs'],
  }
  if (layout === 'catalog') return <div className="rv2-catalog">{reportLayouts.filter(item => item.value !== 'catalog').map(item => <button key={item.value} onClick={() => onChoose(item.value)}><strong>{item.label}</strong><span>Xem báo cáo →</span></button>)}</div>
  return <div className={`rv2-dashboard rv2-layout-${layout}`}>{(panels || arrangements[layout] || arrangements.business).map(key => <div className={`rv2-slot rv2-slot-${key}`} key={key}>{cards[key]}</div>)}</div>
}
