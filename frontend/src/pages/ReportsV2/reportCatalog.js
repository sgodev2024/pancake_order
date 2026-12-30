import prototype from './prototypeCatalog.json'

const detailTitles = new Map(prototype.details.map(([id, detail]) => [id, detail.title]))

export const detailedReports = Object.entries(prototype.reports).flatMap(([group, reports]) =>
  reports.map(([title, id, columns, metrics]) => ({
    value: `detail:${id}`,
    id,
    group: `Bảng báo cáo · ${group}`,
    label: detailTitles.get(id) || title,
    columns: columns ? columns.split('|') : [],
    metrics: metrics ? metrics.split('|') : [],
    kind: 'table',
  })),
)

const widgetPanels = {
  'Báo cáo tương tác lead': ['interactions'],
  'Báo cáo doanh số theo nguồn dữ liệu': ['source'],
  'Báo cáo chuyển đổi đơn hàng': ['funnel'],
  'Báo cáo doanh thu theo sản phẩm': ['productTable'],
  'Báo cáo tổng quan (Số liệu chung)': ['overview'],
  'Báo cáo doanh số theo ngày': ['sales'],
  'Báo cáo xếp hạng sale': ['staff'],
  'Báo cáo giao vận': ['status'],
  'Báo cáo doanh số theo trạng thái': ['statusRevenue'],
  'Báo cáo doanh thu theo chi nhánh': ['shops'],
  'Báo cáo doanh số theo sản phẩm': ['productTable'],
  'Báo cáo chân dung khách hàng': ['customer','new','address','gender','groups'],
  'Dashboard thu ngân (Dashboard)': ['pos','finance'],
  'Báo cáo tỉ lệ lấp đầy': ['occupancy'],
  'Báo cáo doanh thu cửa hàng': ['shops'],
  'Khung giờ đặt lịch': ['bookingHours'],
  'Báo cáo sản phẩm theo số lượng bán': ['products','productTable'],
  'Báo cáo dịch vụ (Dashboard)': ['services'],
  '(TKKH) Giới tính': ['gender'],
  '(TKKH) Địa chỉ': ['address'],
  '(TKKH) Cấp độ khách hàng': ['groups'],
  'Báo cáo doanh thu theo khách hàng': ['customers'],
  'Dashboard khách hàng (Dashboard)': ['customer','new','customers','groups'],
  '(TKKH) Phân nhóm khách hàng': ['new','groups'],
  'Báo cáo sản phẩm (Dashboard)': ['products','productTable'],
  'Báo cáo nhập sản phẩm': ['costs'],
  '(TKĐL) Trạng thái đặt lịch': ['careStatus'],
  'Dashboard lịch hẹn (Dashboard)': ['appointment','careStatus','booking','employees'],
  'Biểu đồ doanh thu': ['sales'],
  'Báo cáo tài chính (Dashboard)': ['finance','costs'],
  'Báo cáo doanh số (Dashboard)': ['overview','sales','shops'],
  'Báo cáo doanh số nhân viên': ['staff'],
  'Báo cáo nhân viên (Dashboard)': ['staff','employees'],
}

export const widgetReports = prototype.ceoGroups.flatMap(group =>
  group.items.map((label, index) => ({
    value: `widget:${group.name}:${index}`,
    group: `Thẻ báo cáo · ${group.name}`,
    label,
    kind: 'widget',
    panels: widgetPanels[label] || [],
    note: ({
      'Báo cáo tương tác lead': 'Hiện có lượt hoàn tất chăm sóc CSKH; còn thiếu lịch sử tương tác của toàn bộ lead marketing và sale.',
      'Báo cáo doanh thu theo sản phẩm': 'Hiện đã có số lượng và số đơn giao thành công. Còn thiếu phân bổ chiết khấu, phí và doanh thu từng dòng sản phẩm.',
      'Báo cáo xếp hạng sale': 'Hiện ghi nhận theo người tạo đơn. Chưa có nguồn xác định độc lập người chốt sale và doanh số upsale.',
      '(TKĐL) Trạng thái đặt lịch': 'Số liệu hiện là trạng thái lịch CSKH. Chưa có trạng thái khách đến hoặc sử dụng dịch vụ.',
      '(TKĐL) Nguồn đặt lịch': 'Chưa có nguồn đặt lịch độc lập. Nguồn đơn mua trước chưa xác nhận nguồn của một lượt đặt dịch vụ.',
    })[label],
  })),
)

export function missingReportSource(report) {
  if (/chấm công/i.test(report.label)) return 'Chưa tích hợp bản ghi chấm công, ca làm và thời gian vào/ra.'
  if (/hoa hồng/i.test(report.label)) return 'Chưa có quy tắc hoa hồng và dữ liệu phân bổ được đối soát theo nhân viên.'
  if (/marketing/i.test(report.label)) return 'Chưa có liên kết lead, nhân viên marketing và chi phí/chiến dịch quảng cáo.'
  if (/nhãn/i.test(report.label)) return 'Chưa có nhãn khách hàng chuẩn hóa và lịch sử gắn nhãn tương ứng từng giao dịch.'
  if (/combo/i.test(report.label)) return 'Chưa có mã combo và quan hệ thành phần combo thống nhất trong chi tiết đơn CRM.'
  if (/kho|nhập sản phẩm/i.test(report.label)) return 'Chưa có sổ nhập xuất, giá nhập và tồn kho thực được đối soát. Tồn ảo bán hàng không phản ánh các chỉ số này.'
  if (/tổng đài/i.test(report.label)) return 'Chưa có nhật ký cuộc gọi, trạng thái bắt máy và thời lượng từ tổng đài.'
  if (/khách hàng sử dụng/i.test(report.label)) return 'Cần thống kê khách hàng duy nhất theo từng sản phẩm và phân biệt mua hàng với sử dụng dịch vụ.'
  return report.note || 'Chưa có dữ liệu nghiệp vụ đủ để tính đúng các chỉ số của báo cáo này.'
}

export const allDetailedReports = [...detailedReports, ...widgetReports]

// Every column is mapped explicitly. Similar names do not imply equivalent metrics.
export function tableSource(report, data) {
  const buyers = data.buyer_metrics || {}
  const buyerSummary = {
    label: 'Khách mua thành công trong kỳ',
    total: buyers.total,
    new_count: buyers.new,
    returning_count: buyers.returning,
    new_revenue: buyers.new_revenue,
    returning_revenue: buyers.returning_revenue,
    new_ratio: buyers.total ? buyers.new / buyers.total * 100 : 0,
    returning_ratio: buyers.total ? buyers.returning / buyers.total * 100 : 0,
    new_average: buyers.new ? buyers.new_revenue / buyers.new : 0,
    returning_average: buyers.returning ? buyers.returning_revenue / buyers.returning : 0,
  }
  const staff = {
    rows: data.staff || [],
    fields: { Sale: 'label', Tên: 'label', 'Tài khoản': 'label', 'Nhân sự': 'label', 'Số đơn': 'orders', 'Tổng doanh số': 'sales', 'Giá trị đơn': 'average', 'Tổng chung: Doanh số tổng': 'sales' },
    note: 'Theo người tạo đơn. Tổng doanh số gồm tất cả trạng thái; doanh thu chỉ tính Đã nhận và Đã thu tiền. Chưa có phân tách upsale hoặc người chốt sale độc lập.',
  }
  const customers = {
    rows: data.customers || [],
    fields: { 'Khách hàng': 'label', Tên: 'label', 'Số lần mua': 'orders', 'Số đơn': 'orders', 'Số đơn hàng': 'orders', 'Loại khách': 'segment', 'Doanh số': 'revenue', 'Doanh số (6)': 'revenue' },
    note: 'Top 50 hồ sơ khách có đơn giao thành công trong kỳ. Số lần mua tính bằng số đơn thành công. Dữ liệu theo từng hồ sơ trong cửa hàng.',
  }
  const products = {
    rows: data.products || [],
    fields: { Tên: 'label', 'Tên sản phẩm': 'label', 'Số lượng': 'quantity' },
    note: 'Top 50 tên sản phẩm theo số lượng trong đơn giao thành công. Chưa phân bổ giảm giá và phí của toàn đơn xuống từng sản phẩm.',
  }
  const sources = {
    rows: data.channels || [],
    fields: { 'Tên kênh bán hàng': 'label', 'Tổng doanh thu': 'revenue', 'Giá trị TB đơn': 'delivered_average' },
    note: 'Kênh tạo đơn trong CRM gồm Pancake, POS và Hương Chất Web. Kênh tạo đơn chưa xác nhận hình thức giao dịch trực tiếp tại cửa hàng.',
  }
  const specs = {
    'report-doanh-so-tong-quat': staff,
    'report-phong-than-bang': { ...staff, fields: { Tên: 'label', 'Số Đơn Chốt': null, 'Doanh số': 'sales' } },
    'report-bang-xep-hang-sale': staff,
    'report-sale-theo-nguon-landing': { ...staff, fields: { Tên: 'label', 'Tổng cộng: Số đơn hoàn': 'returned', 'Tổng cộng: TL hoàn': 'return_rate', 'Tổng cộng: Doanh số': 'sales' } },
    'report-tong-hop-ban-hang': staff,
    'report-toi-uu-sale': staff,
    'report-theo-khach-hang': customers,
    'report-khach-hang-cu-moi': {
      rows: buyers.total ? [buyerSummary] : [],
      fields: { Tên: 'label', 'Số khách hàng': 'total', 'Khách hàng mới': 'new_count', 'Tỷ lệ KH mới': 'new_ratio', 'Doanh số KH mới': 'new_revenue', 'Doanh số TB KH mới': 'new_average', 'Khách hàng cũ': 'returning_count', 'Tỷ lệ KH cũ': 'returning_ratio', 'Doanh số KH cũ': 'returning_revenue', 'Doanh số TB KH cũ': 'returning_average' },
      note: 'Khách có đơn giao thành công trong kỳ. Khách cũ đã có đơn giao thành công trước kỳ trong cùng cửa hàng. Doanh số TB ở đây là doanh thu giao thành công / số khách của nhóm.',
    },
    'report-solieu-khachhang-quaylai': {
      rows: buyers.total ? [buyerSummary] : [],
      fields: { Tên: 'label', 'Khách đã mua': 'total', 'Khách quay lại': 'returning_count', 'Tỷ lệ quay lại': 'returning_ratio', 'Doanh số': 'returning_revenue' },
      note: 'Mẫu số là khách mua thành công trong kỳ lọc. Khách quay lại có lịch sử giao thành công trước kỳ. Doanh số là doanh thu của nhóm quay lại trong kỳ.',
    },
    'customers': customers,
    'product': products,
    'report-tyle-chotdon-sanpham': products,
    'report-tong-the-theo-kenh-ban-hang': sources,
    'report-view-xu-huong': { rows: data.days || [], fields: { 'Thời gian': 'label', 'Giá trị': 'revenue' }, note: 'Xu hướng doanh thu giao thành công theo ngày tạo đơn.' },
    'chi-nhanh': { rows: data.shops || [], fields: { 'Tên chi nhánh': 'label', 'Số đơn hàng': 'orders', 'Doanh số (5)': 'sales' }, note: 'Theo ngày tạo đơn và cửa hàng. Chưa có ngày thanh toán, sổ thu chi hoặc ngân hàng đối soát.' },
    'daily': { rows: data.days || [], fields: { 'Số đơn hàng': 'orders', 'Doanh số (5)': 'sales' }, note: 'Theo ngày tạo đơn. Cột ngày thanh toán chưa có nguồn đối soát.' },
    'report-cong-viec-sale': { rows: data.care?.staff || [], fields: { 'Nhân sự': 'label' }, note: 'Dữ liệu người chăm sóc đã có; các khái niệm lead sale, nhận lead và tỷ lệ chốt cần nguồn liên kết riêng.' },
    'report-thoi-gian-phan-hoi-trung-binh': { rows: data.care?.staff || [], fields: { 'Nhân sự': 'label' }, note: 'Chưa có thời điểm tiếp nhận và phản hồi đầu tiên để tính độ trễ phản hồi.' },
  }
  const source = specs[report.id] || { rows: [], fields: {}, note: 'Chưa có dữ liệu nguồn đủ để tính đúng các chỉ số của báo cáo này.' }
  const rows = source.rows.map(row => ({
    ...row,
    label: ({ local_pos: 'POS', pancake: 'Pancake', huongchat_web: 'Hương Chất Web' })[row.label] || row.label,
    average: Number(row.orders) ? Number(row.sales) / Number(row.orders) : 0,
    delivered_average: Number(row.delivered) ? Number(row.revenue) / Number(row.delivered) : 0,
    return_rate: Number(row.orders) ? Number(row.returned) / Number(row.orders) * 100 : 0,
  }))
  return { ...source, rows }
}
